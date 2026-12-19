<?php // tests/Admin/SchemaTest.php
namespace Kip\Tests\Admin;
use Kip\Admin\Schema;
use Kip\Database;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    private Schema $schema;
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database('sqlite::memory:');
        $this->db->query('CREATE TABLE _migrations (name TEXT PRIMARY KEY, batch INTEGER, run_at TEXT)');
        $this->db->query('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, body TEXT)');
        $this->db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, is_admin INTEGER DEFAULT 0)');
        $this->schema = new Schema($this->db);
    }

    public function test_tables_lists_user_tables_only(): void
    {
        $this->assertSame(['posts', 'users'], $this->schema->tables()); // _migrations and sqlite_* excluded
    }

    public function test_tables_leaves_out_virtual_tables_and_the_tables_sqlite_keeps_for_them(): void
    {
        // a row typed into an FTS index's own tables corrupts it ("database disk image is malformed")
        $this->db->query('CREATE VIRTUAL TABLE posts_fts USING fts5(title)');
        $this->db->query("CREATE VIRTUAL TABLE posts_vocab USING fts5vocab(posts_fts, 'row')");
        $this->db->query('CREATE TABLE posts_fts_notes (id INTEGER PRIMARY KEY)'); // a user table that only shares the prefix
        $this->assertSame(['posts', 'posts_fts_notes', 'users'], (new Schema($this->db))->tables());
        $this->assertFalse((new Schema($this->db))->has('posts_fts_data'));
    }

    public function test_tables_leaves_out_the_tables_kept_for_fts4_and_rtree_indexes(): void
    {
        // these use other suffixes than FTS5 (_segments, _segdir, _stat; _node, _rowid, _parent)
        $this->db->query('CREATE VIRTUAL TABLE notes_fts USING fts4(body)');
        $this->db->query('CREATE VIRTUAL TABLE places USING rtree(id, min_x, max_x)');
        $this->assertSame(['posts', 'users'], (new Schema($this->db))->tables());
    }

    public function test_has_rejects_unknown_and_metachar_names(): void
    {
        $this->assertTrue($this->schema->has('posts'));
        $this->assertFalse($this->schema->has('nope'));
        $this->assertFalse($this->schema->has('posts"; DROP TABLE users;--'));
        $this->assertFalse($this->schema->has('_migrations'));
    }

    public function test_columns_returns_pragma_metadata(): void
    {
        $cols = $this->schema->columns('posts');
        $this->assertSame(['id', 'title', 'body'], array_column($cols, 'name'));
        $this->assertSame(1, (int) $cols[0]['pk']);
        $this->assertSame(1, (int) $cols[1]['notnull']);
    }

    public function test_columns_on_unknown_table_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->schema->columns('nope');
    }

    public function test_foreign_key_columns_lists_each_referencing_column_once(): void
    {
        $this->db->query('CREATE TABLE prefs (user_id INTEGER PRIMARY KEY REFERENCES users(id), editor_id INTEGER REFERENCES users(id), note TEXT)');
        $this->db->query('CREATE TABLE edits (post_id INTEGER, user_id INTEGER, FOREIGN KEY (post_id) REFERENCES posts(id), FOREIGN KEY (post_id, user_id) REFERENCES pairs(a, b))');
        $this->assertSame(['editor_id', 'user_id'], $this->sorted($this->schema->foreignKeyColumns('prefs')));
        $this->assertSame(['post_id', 'user_id'], $this->sorted($this->schema->foreignKeyColumns('edits'))); // post_id sits in two keys, listed once
    }

    public function test_foreign_key_columns_is_empty_for_a_table_without_references(): void
    {
        $this->assertSame([], $this->schema->foreignKeyColumns('posts'));
    }

    public function test_foreign_key_columns_on_unknown_table_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->schema->foreignKeyColumns('posts"; DROP TABLE users;--');
    }

    public function test_count(): void
    {
        $this->db->query("INSERT INTO posts (title) VALUES ('a'), ('b')");
        $this->assertSame(2, $this->schema->count('posts'));
    }

    public function test_count_runs_one_query_per_table_per_instance(): void
    {
        $this->schema->count('posts'); // warms the tables() catalog and the count cache (assertKnown queries once)
        $queries = 0;
        $this->db->onQuery(function () use (&$queries): void { $queries++; });
        $this->assertSame($this->schema->count('posts'), $this->schema->count('posts'));
        $this->assertSame(0, $queries); // the repeat costs nothing
    }

    /** @param list<string> $names */
    private function sorted(array $names): array
    {
        sort($names);
        return $names;
    }
}
