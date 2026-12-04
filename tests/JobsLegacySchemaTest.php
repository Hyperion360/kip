<?php // tests/JobsLegacySchemaTest.php
namespace Kip\Tests;

use Kip\Database;
use Kip\Jobs;
use PHPUnit\Framework\TestCase;

/**
 * An app migrated before the run_at/attempts columns existed (Kiption, and
 * every app created before this release) must see exactly today's queue:
 * same SQL, same outcomes. The table here is the 008 migration's, by hand.
 */
final class JobsLegacySchemaTest extends TestCase
{
    private Database $db;
    /** @var list<string> */
    private array $sql = [];

    protected function setUp(): void
    {
        $this->db = new Database('sqlite::memory:');
        $this->db->query("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, job_class TEXT NOT NULL, payload TEXT,
            status TEXT NOT NULL DEFAULT 'pending', error TEXT, created_at TEXT NOT NULL, ran_at TEXT
        )");
        $this->db->onQuery(function (string $sql): void { $this->sql[] = $sql; });
    }

    public function test_plain_enqueue_runs_today_exact_insert(): void
    {
        (new Jobs($this->db))->enqueue(Fixtures\Jobs\NoopJob::class, ['a' => 1]);
        $this->assertSame(['INSERT INTO jobs (job_class, payload, status, created_at) VALUES (?, ?, ?, ?)'], $this->sql);
    }

    public function test_a_job_runs_to_done_on_the_old_schema(): void
    {
        $jobs = new Jobs($this->db);
        $id = $jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $row = $jobs->runNext();
        $this->assertSame($id, (int) $row['id']);
        $this->assertSame('done', $row['status']);
    }

    public function test_recover_stale_fails_a_dead_worker_row_on_the_old_schema(): void
    {
        $jobs = new Jobs($this->db);
        $id = $jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $jobs->claim();
        $this->db->query('UPDATE jobs SET ran_at = ? WHERE id = ?', [date('c', time() - 600), $id]);
        $this->assertSame(['requeued' => 0, 'failed' => 1], $jobs->recoverStale(300));
        $this->assertSame('failed', $this->db->one('SELECT status FROM jobs WHERE id = ?', [$id])['status']);
    }

    public function test_a_failure_is_terminal_on_the_old_schema(): void
    {
        $jobs = new Jobs($this->db);
        $jobs->enqueue(Fixtures\Jobs\FailingJob::class, []);
        $this->assertSame('failed', $jobs->runNext()['status']);
        $this->assertNull($jobs->runNext());
    }

    public function test_asking_for_a_delay_names_the_migration(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('run_at');
        (new Jobs($this->db))->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
    }

    public function test_asking_for_retries_names_the_migration(): void
    {
        $this->expectException(\LogicException::class);
        (new Jobs($this->db))->enqueue(Fixtures\Jobs\NoopJob::class, [], maxAttempts: 3);
    }

    public function test_the_probe_runs_once_per_instance(): void
    {
        $jobs = new Jobs($this->db);
        $jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $this->sql = [];
        $jobs->runNext();
        $jobs->runNext();
        $probes = array_filter($this->sql, static fn (string $s): bool => str_contains($s, 'max_attempts'));
        $this->assertCount(1, $probes);
    }
}
