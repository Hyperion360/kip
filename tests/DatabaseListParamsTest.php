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

    public function test_positional_list_expands_to_one_placeholder_per_item(): void
    {
        $rows = $this->db->all('SELECT name FROM t WHERE id IN (?) ORDER BY id', [[1, 3]]);
        $this->assertSame(['a', 'c'], self::names($rows));
        $this->assertSame(['SELECT name FROM t WHERE id IN (?, ?) ORDER BY id'], $this->seen);
    }

    public function test_lists_and_scalars_keep_their_order(): void
    {
        $rows = $this->db->all(
            'SELECT name FROM t WHERE id IN (?) AND name <> ? AND id IN (?) ORDER BY id',
            [[1, 2, 3], 'b', [3, 1]]
        );
        $this->assertSame(['a', 'c'], self::names($rows));
    }

    public function test_list_items_are_bound_not_inlined(): void // threat model: SQLi
    {
        $rows = $this->db->all('SELECT name FROM t WHERE name IN (?)', [["a') OR 1=1 --", 'b']]);
        $this->assertSame(['b'], self::names($rows));
    }

    public function test_question_mark_inside_a_string_literal_is_not_a_placeholder(): void
    {
        $rows = $this->db->all("SELECT name, 'it''s ?' AS q FROM t WHERE id IN (?) ORDER BY id", [[2, 4]]);
        $this->assertSame(['b', 'd'], self::names($rows));
        $this->assertSame("it's ?", $rows[0]['q']);
    }

    public function test_question_mark_inside_comments_is_not_a_placeholder(): void
    {
        $rows = $this->db->all("SELECT name FROM t -- really?\n WHERE /* or ? */ id IN (?)", [[4]]);
        $this->assertSame(['d'], self::names($rows));
    }

    public function test_question_mark_inside_a_quoted_identifier_is_not_a_placeholder(): void
    {
        $rows = $this->db->all('SELECT name, "we?rd" FROM t WHERE id IN (?)', [[1]]);
        $this->assertSame(['a'], self::names($rows));
    }

    public function test_null_items_are_allowed(): void
    {
        $rows = $this->db->all('SELECT name FROM t WHERE id IN (?)', [[null, 2]]);
        $this->assertSame(['b'], self::names($rows));
    }

    public function test_one_and_query_expand_too(): void
    {
        $this->assertSame('c', $this->db->one('SELECT name FROM t WHERE id IN (?)', [[3]])['name'] ?? null);
        $this->assertSame(2, $this->db->query('DELETE FROM t WHERE id IN (?)', [[1, 2]])->rowCount());
    }

    public function test_named_list_expands(): void
    {
        $rows = $this->db->all('SELECT name FROM t WHERE id IN (:ids) AND name <> :skip ORDER BY id', ['ids' => [1, 2, 3], 'skip' => 'b']);
        $this->assertSame(['a', 'c'], self::names($rows));
        $this->assertSame(['SELECT name FROM t WHERE id IN (:ids__0, :ids__1, :ids__2) AND name <> :skip ORDER BY id'], $this->seen);
    }

    public function test_named_key_may_carry_its_colon(): void
    {
        $rows = $this->db->all('SELECT name FROM t WHERE id IN (:ids)', [':ids' => [4]]);
        $this->assertSame(['d'], self::names($rows));
    }

    public function test_named_placeholder_inside_a_literal_is_left_alone(): void
    {
        $rows = $this->db->all("SELECT name, ':ids' AS q FROM t WHERE id IN (:ids)", ['ids' => [1]]);
        $this->assertSame(':ids', $rows[0]['q']);
    }

    public function test_a_longer_name_sharing_a_prefix_is_not_rewritten(): void
    {
        $rows = $this->db->all('SELECT name FROM t WHERE id IN (:id) OR name = :idname', ['id' => [1], 'idname' => 'c']);
        $this->assertSame(['a', 'c'], self::names($rows));
    }

    public function test_named_list_missing_from_the_sql_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(':ids');
        $this->db->all('SELECT name FROM t WHERE id = :id', ['id' => 1, 'ids' => [1]]);
    }

    public function test_expanded_name_colliding_with_a_given_key_throws(): void // threat model: silent rebinding
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->db->all('SELECT name FROM t WHERE id IN (:ids) OR id = :ids__0', ['ids' => [1], 'ids__0' => 2]);
    }
}
