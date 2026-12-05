<?php // tests/Migrations/JobsPlanTest.php
namespace Kip\Tests\Migrations;

use Kip\Database;
use Kip\Jobs;
use Kip\Migrations\Migrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every jobs query Kip\Jobs issues must plan as an index seek, never a SCAN
 * and never a TEMP B-TREE sort, once an app's own migrations have run
 * (the /db-optimize standard). The SQL is captured from Jobs itself through
 * the onQuery tap, so a query rewritten in Jobs is checked as written, and
 * the inventory is asserted non-vacuous so a silently-changed code path
 * cannot pass an empty gate (codex fold F15).
 */
final class JobsPlanTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function apps(): array
    {
        $root = dirname(__DIR__, 2);
        return ['skeleton' => [$root . '/skeleton/app/migrations'], 'blog' => [$root . '/examples/blog/app/migrations']];
    }

    #[DataProvider('apps')]
    public function test_jobs_queries_never_scan_or_sort(string $migrations): void
    {
        $db = new Database('sqlite::memory:');
        (new Migrator($db, $migrations))->migrate();

        $sql = [];
        $db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        $jobs = new Jobs($db);
        $jobs->enqueue(PlanQuietJob::class, ['n' => 1]);
        $jobs->enqueue(PlanBoomJob::class, ['n' => 2]);
        $this->assertSame('done', $jobs->runNext()['status']);
        $this->assertSame('failed', $jobs->runNext()['status']);
        $jobs->enqueue(PlanBoomJob::class, ['n' => 3], maxAttempts: 2);
        $this->assertSame('pending', $jobs->runNext()['status']); // the retry write is captured
        $this->assertNull($jobs->runNext()); // empty-queue read path captured too (the retry is not due)
        $jobs->recoverStale(3600); // the stale-row read
        $db->onQuery(static fn () => null);

        // EXPLAIN covers the read and claim/mark shapes; the INSERT is pinned by
        // presence below (EXPLAIN QUERY PLAN rejects nothing here, but the write
        // is not the interesting plan).
        $checked = array_values(array_unique(array_filter($sql, static fn (string $q): bool =>
            (str_starts_with(ltrim($q), 'SELECT') || str_starts_with(ltrim($q), 'UPDATE')) && str_contains($q, 'jobs'))));
        $this->assertNotEmpty($checked);
        // The gate is non-vacuous: each statement shape Jobs owns is present.
        $all = implode("\n", $sql);
        $this->assertStringContainsString('INSERT INTO jobs', $all);
        $this->assertStringContainsString('FROM jobs WHERE status', $all);
        $this->assertStringContainsString('UPDATE jobs SET status', $all);
        $this->assertStringContainsString('WHERE id = ?', $all);
        $this->assertStringContainsString('run_at IS NULL OR run_at <= ?', $all); // the claim UPDATE's due recheck
        $this->assertStringContainsString('run_at IS NULL ORDER BY id LIMIT 1', $all); // the claim read, immediate arm
        $this->assertStringContainsString('run_at <= ? ORDER BY run_at, id LIMIT 1', $all); // the claim read, delayed arm
        $this->assertStringContainsString('SET status = ?, error = ?, run_at = ?', $all); // the retry write

        foreach ($checked as $q) {
            $plan = array_column($db->all('EXPLAIN QUERY PLAN ' . $q), 'detail');
            foreach ($plan as $line) {
                $this->assertStringStartsNotWith('SCAN jobs', $line, "{$q}\n" . implode("\n", $plan));
                $this->assertStringNotContainsString('TEMP B-TREE', $line, "{$q}\n" . implode("\n", $plan));
            }
        }
        // SQLite accepts any alias, so name the ones MySQL or PostgreSQL would
        // refuse: "AS delayed" once broke every MySQL claim with a syntax error.
        preg_match_all('/\bAS\s+(\w+)/i', $all, $aliases);
        $this->assertNotSame([], $aliases[1], 'the claim read names its derived tables');
        foreach ($aliases[1] as $alias) {
            $this->assertNotContains(strtolower($alias), self::RESERVED, "alias {$alias} is a reserved word on MySQL or PostgreSQL");
        }
    }

    /** Reserved on MySQL 8 or PostgreSQL 16 and plausible as a table alias. */
    private const RESERVED = ['delayed', 'current', 'range', 'rank', 'row', 'rows', 'window', 'order', 'group', 'key', 'keys',
        'limit', 'offset', 'user', 'all', 'any', 'both', 'case', 'check', 'default', 'desc', 'do', 'end', 'from', 'grant',
        'high_priority', 'low_priority', 'lag', 'lead', 'leading', 'trailing', 'match', 'natural', 'new', 'old', 'outer',
        'primary', 'read', 'release', 'returning', 'schema', 'select', 'session_user', 'some', 'table', 'to', 'union',
        'unique', 'usage', 'using', 'when', 'where', 'with', 'write'];
}

final class PlanQuietJob
{
    public function handle(array $payload): void {}
}

final class PlanBoomJob
{
    public function handle(array $payload): void
    {
        throw new \RuntimeException('plan test failure path');
    }
}
