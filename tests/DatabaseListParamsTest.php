<?php
namespace Kip\Tests;

use Kip\Database;
use PHPUnit\Framework\TestCase;

/**
 * A list value expands to one bound placeholder per item. The first test is
 * the backward-compatibility guard: with no list present, the SQL reaching
 * PDO (seen through the onQuery tap) is the caller's string, unchanged.
 */
final class DatabaseListParamsTest extends TestCase
{
    private Database $db;
    /** @var list<string> */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->db = new Database('sqlite::memory:');
        $this->db->query('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT, "we?rd" TEXT)');
        foreach (['a', 'b', 'c', 'd'] as $n) {
            $this->db->query('INSERT INTO t (name) VALUES (?)', [$n]);
        }
        $this->db->onQuery(function (string $sql): void { $this->seen[] = $sql; });
    }

    /** @param list<array<array-key, mixed>> $rows @return list<mixed> */
    private static function names(array $rows): array
    {
        return array_column($rows, 'name');
    }

    public function test_sql_without_a_list_reaches_pdo_unchanged(): void
    {
        $sql = "SELECT name FROM t WHERE id = ? AND name <> '?' -- why?\n";
        $this->db->all($sql, [1]);
        $this->assertSame([$sql], $this->seen);
    }
}
