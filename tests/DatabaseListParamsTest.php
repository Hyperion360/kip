<?php
declare(strict_types=1);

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

    public function test_empty_list_throws_with_advice(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('empty list');
        $this->db->all('SELECT name FROM t WHERE id IN (?)', [[]]);
    }

    public function test_list_with_keys_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('plain list');
        $this->db->all('SELECT name FROM t WHERE id IN (?)', [['a' => 1]]);
    }

    public function test_nested_array_item_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('holds an item of type array');
        $this->db->all('SELECT name FROM t WHERE id IN (?)', [[[1]]]);
    }

    public function test_object_item_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stdClass');
        $this->db->all('SELECT name FROM t WHERE id IN (?)', [[new \stdClass()]]);
    }

    public function test_placeholder_count_mismatch_throws_when_a_list_is_present(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('1 ? placeholder(s) but 2 parameter(s)');
        $this->db->all('SELECT name FROM t WHERE id IN (?)', [[1], 'extra']);
    }

    public function test_too_few_parameters_throws_when_a_list_is_present(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more ? placeholders');
        $this->db->all('SELECT name FROM t WHERE id IN (?) AND name = ?', [[1]]);
    }

    public function test_unterminated_literal_does_not_hang(): void
    {
        $this->expectException(\PDOException::class); // PDO reports the bad SQL; the scanner just ends
        $this->db->all("SELECT name FROM t WHERE id IN (?) AND name = 'oops", [[1]]);
    }

    public function test_double_question_mark_passes_through_untouched(): void
    {
        // onQuery fires before prepare(), so the swallowed PDOException cannot hide the rewritten text.
        try {
            $this->db->all('SELECT name FROM t WHERE id IN (?) AND name <> ?? ', [[1, 2]]);
        } catch (\PDOException) {
            // The driver may reject ?? as SQL; only the rewritten text matters here.
        }
        $this->assertSame(['SELECT name FROM t WHERE id IN (?, ?) AND name <> ?? '], $this->seen);
    }

    public function test_list_vs_list_name_collision_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(':a__0');
        $this->db->all('SELECT name FROM t WHERE id IN (:a) OR id IN (:a__0)', ['a' => [1, 2], 'a__0' => [5]]);
    }

    public function test_colon_prefixed_scalar_collision_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(':ids__0');
        $this->db->all('SELECT name FROM t WHERE id IN (:ids) OR id = :ids__0', ['ids' => [1], ':ids__0' => 2]);
    }

    public function test_a_name_is_not_rewritten_inside_a_longer_name_with_digits(): void
    {
        $rows = $this->db->all('SELECT name FROM t WHERE id IN (:id) OR id = :id_2', ['id' => [1], 'id_2' => 3]);
        $this->assertSame(['a', 'c'], self::names($rows));
        $this->assertSame(['SELECT name FROM t WHERE id IN (:id__0) OR id = :id_2'], $this->seen);
    }

    public function test_a_double_colon_cast_next_to_a_named_list_is_left_alone(): void
    {
        // onQuery fires before prepare(), so the swallowed PDOException cannot hide the rewritten text.
        try {
            $this->db->all('SELECT name FROM t WHERE id IN (:ids) AND name::text = :n', ['ids' => [1, 2], 'n' => 'a']);
        } catch (\PDOException) {
            // SQLite has no :: cast; the rewritten text is what this test pins.
        }
        $this->assertSame(['SELECT name FROM t WHERE id IN (:ids__0, :ids__1) AND name::text = :n'], $this->seen);
    }

    public function test_positional_params_with_holes_throw_a_clear_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('array_values()');
        $this->db->all('SELECT name FROM t WHERE id IN (?) AND name = ?', [0 => [1, 2], 2 => 'x']);
    }
}
