<?php // tests/Admin/AdminWriteTest.php
namespace Kip\Tests\Admin;
use Kip\App;
use Kip\Database;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class AdminWriteTest extends TestCase
{
    private App $app;
    private Database $db;
    private TestClient $client;

    protected function setUp(): void
    {
        $this->app = new App([
            'env' => 'dev',
            'db' => ['dsn' => 'sqlite::memory:'],
            'admin' => ['enabled' => true],
            'controller_namespace' => 'Kip\\Tests\\Fixtures\\Controllers\\',
            'views' => dirname(__DIR__) . '/Fixtures/views',
        ]);
        $this->db = $this->app->container->make(Database::class);
        $this->db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT, is_admin INTEGER NOT NULL DEFAULT 0)');
        $this->db->query('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, body TEXT, created_at TEXT)');
        $this->db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('admin@x.com', 'ORIGINALHASH', 1)");
        $this->client = (new TestClient($this->app))->actingAs(1);
    }

    public function test_create_form_renders_columns(): void
    {
        $res = $this->client->get('/admin/create/posts');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('name="title"', $res->body);
        $this->assertStringContainsString('name="body"', $res->body);
        $this->assertStringNotContainsString('name="id"', $res->body);         // pk never editable
        $this->assertStringNotContainsString('name="created_at"', $res->body); // *_at auto-managed
    }

    public function test_store_inserts_and_redirects(): void
    {
        $res = $this->client->postWithToken('/admin/store/posts', ['title' => 'Hi', 'body' => 'B']);
        $this->assertSame(302, $res->status);
        $row = $this->db->one('SELECT * FROM posts WHERE title = ?', ['Hi']);
        $this->assertNotNull($row);
        $this->assertNotSame('', (string) $row['created_at']);                 // auto-filled
    }

    public function test_store_without_token_is_403(): void
    {
        $this->assertSame(403, $this->client->post('/admin/store/posts', ['title' => 'x'])->status);
        $this->assertNull($this->db->one('SELECT * FROM posts WHERE title = ?', ['x']));
    }

    public function test_store_missing_required_field_is_422(): void
    {
        $this->assertSame(422, $this->client->postWithToken('/admin/store/posts', ['title' => '', 'body' => 'B'])->status);
    }

    public function test_update_edits_row(): void
    {
        $this->db->query("INSERT INTO posts (title, body, created_at) VALUES ('Old', 'B', '2026-01-01')");
        $res = $this->client->postWithToken('/admin/update/posts/1', ['title' => 'New', 'body' => 'B2']);
        $this->assertSame(302, $res->status);
        $this->assertSame('New', $this->db->one('SELECT title FROM posts WHERE id = 1')['title']);
        $this->assertSame('2026-01-01', $this->db->one('SELECT created_at FROM posts WHERE id = 1')['created_at']); // untouched
    }

    public function test_delete_removes_row(): void
    {
        $this->db->query("INSERT INTO posts (title, created_at) VALUES ('Doomed', '2026-01-01')");
        $res = $this->client->postWithToken('/admin/delete/posts/1', []);
        $this->assertSame(302, $res->status);
        $this->assertNull($this->db->one('SELECT * FROM posts WHERE id = 1'));
    }

    public function test_delete_has_a_zero_js_confirmation_step(): void // destructive actions are two-click
    {
        $this->db->query("INSERT INTO posts (title, created_at) VALUES ('Guarded', '2026-01-01')");
        $confirm = $this->client->get('/admin/confirmdelete/posts/1');
        $this->assertSame(200, $confirm->status);
        $this->assertStringContainsString('action="/admin/delete/posts/1"', $confirm->body);
        $this->assertNotNull($this->db->one('SELECT * FROM posts WHERE id = 1')); // GET alone deletes nothing
        $this->assertSame(404, $this->client->get('/admin/confirmdelete/posts/999')->status);
    }

    public function test_password_hash_never_rendered_and_blank_keeps_hash(): void
    {
        $form = $this->client->get('/admin/edit/users/1');
        $this->assertStringNotContainsString('ORIGINALHASH', $form->body);
        $this->client->postWithToken('/admin/update/users/1', ['email' => 'admin@x.com', 'password_hash' => '', 'is_admin' => '1']);
        $this->assertSame('ORIGINALHASH', $this->db->one('SELECT password_hash FROM users WHERE id = 1')['password_hash']);
    }

    public function test_browse_never_renders_the_password_hash(): void // pentest: the title attribute carried it
    {
        $res = $this->client->get('/admin/browse/users');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('admin@x.com', $res->body);
        $this->assertStringNotContainsString('ORIGINALHASH', $res->body);
    }

    public function test_nul_byte_password_is_a_form_error_not_a_500(): void
    {
        $res = $this->client->postWithToken('/admin/update/users/1', ['email' => 'admin@x.com', 'password_hash' => "new\0pass", 'is_admin' => '1']);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('password cannot contain a NUL byte', $res->body);
        $this->assertSame('ORIGINALHASH', $this->db->one('SELECT password_hash FROM users WHERE id = 1')['password_hash']);
    }

    public function test_nonblank_password_is_rehashed(): void
    {
        $this->client->postWithToken('/admin/update/users/1', ['email' => 'admin@x.com', 'password_hash' => 'newpw123', 'is_admin' => '1']);
        $hash = $this->db->one('SELECT password_hash FROM users WHERE id = 1')['password_hash'];
        $this->assertTrue(password_verify('newpw123', $hash));
    }

    public function test_checkbox_absent_means_zero(): void
    {
        $this->client->postWithToken('/admin/update/users/1', ['email' => 'admin@x.com', 'password_hash' => '']); // is_admin unchecked
        $this->assertSame(0, (int) $this->db->one('SELECT is_admin FROM users WHERE id = 1')['is_admin']);
    }

    public function test_edit_missing_row_is_404(): void
    {
        $this->assertSame(404, $this->client->get('/admin/edit/posts/999')->status);
    }

    public function test_update_missing_row_is_404_and_writes_nothing(): void
    {
        $this->assertSame(404, $this->client->postWithToken('/admin/update/posts/999', ['title' => 'x'])->status);
        $this->assertNull($this->db->one('SELECT * FROM posts WHERE id = 999'));
    }

    public function test_store_users_with_blank_password_is_422(): void
    {
        $this->assertSame(422, $this->client->postWithToken('/admin/store/users', ['email' => 'x@y.z', 'password_hash' => ''])->status);
        $this->assertNull($this->db->one('SELECT * FROM users WHERE email = ?', ['x@y.z']));
    }

    public function test_store_on_table_with_no_editable_columns_is_422(): void // INSERT () () is invalid SQL
    {
        $this->db->query('CREATE TABLE blobs_only (id INTEGER PRIMARY KEY, payload BLOB)');
        $this->assertSame(422, $this->client->postWithToken('/admin/store/blobs_only', [])->status);
    }

    /** A NOT NULL column with a DEFAULT, like an app's categories table. SQLite applies a default only when the column is left out. */
    private function createCategories(): void
    {
        $this->db->query("CREATE TABLE categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parent_id INTEGER REFERENCES categories (id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            slug TEXT NOT NULL UNIQUE,
            description TEXT NOT NULL DEFAULT '',
            locked INTEGER NOT NULL DEFAULT 0,
            position INTEGER NOT NULL DEFAULT 0
        )");
    }

    public function test_store_leaves_blank_not_null_columns_to_their_defaults(): void
    {
        $this->createCategories();
        $res = $this->client->postWithToken('/admin/store/categories', [
            'parent_id' => '', 'name' => 'Fantasy', 'slug' => 'fantasy', 'description' => '', 'locked' => '', 'position' => '',
        ]);
        $this->assertSame(302, $res->status);
        $row = $this->db->one('SELECT * FROM categories WHERE slug = ?', ['fantasy']);
        $this->assertSame('', $row['description']);
        $this->assertSame(0, (int) $row['locked']);
        $this->assertSame(0, (int) $row['position']);
        $this->assertNull($row['parent_id']); // nullable: blank still means NULL
    }

    public function test_update_clearing_a_not_null_text_column_writes_an_empty_string(): void
    {
        $this->createCategories();
        $this->db->query("INSERT INTO categories (name, slug, description, position) VALUES ('Fantasy', 'fantasy', 'Old', 3)");
        $res = $this->client->postWithToken('/admin/update/categories/1', [
            'parent_id' => '', 'name' => 'Fantasy', 'slug' => 'fantasy', 'description' => '', 'locked' => '0', 'position' => '3',
        ]);
        $this->assertSame(302, $res->status);
        $this->assertSame('', $this->db->one('SELECT description FROM categories WHERE id = 1')['description']);
    }

    public function test_update_clearing_a_not_null_number_column_is_422_naming_it(): void
    {
        $this->createCategories();
        $this->db->query("INSERT INTO categories (name, slug, position) VALUES ('Fantasy', 'fantasy', 3)");
        $res = $this->client->postWithToken('/admin/update/categories/1', [
            'parent_id' => '', 'name' => 'Fantasy', 'slug' => 'fantasy', 'description' => '', 'locked' => '0', 'position' => '',
        ]);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('position is required', $res->body);
        $this->assertSame(3, (int) $this->db->one('SELECT position FROM categories WHERE id = 1')['position']);
    }

    public function test_update_clearing_a_column_whose_default_is_not_empty_is_422(): void // '' would be a silent wrong value
    {
        $this->db->query("CREATE TABLE imports (id INTEGER PRIMARY KEY, importer TEXT NOT NULL DEFAULT 'efiction')");
        $this->db->query("INSERT INTO imports (importer) VALUES ('efiction')");
        $res = $this->client->postWithToken('/admin/update/imports/1', ['importer' => '']);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('importer is required', $res->body);
        $this->assertSame(302, $this->client->postWithToken('/admin/store/imports', ['importer' => ''])->status); // create still takes the default
        $this->assertSame('efiction', $this->db->one('SELECT importer FROM imports WHERE id = 2')['importer']);
    }

    public function test_edit_form_marks_not_null_number_columns_required_but_not_text_ones(): void
    {
        $this->createCategories();
        $this->db->query("INSERT INTO categories (name, slug) VALUES ('Fantasy', 'fantasy')");
        $edit = $this->client->get('/admin/edit/categories/1')->body;
        $this->assertMatchesRegularExpression('/name="position" value="0" required/', $edit);
        $this->assertDoesNotMatchRegularExpression('/name="description" required/', $edit);
        $create = $this->client->get('/admin/create/categories')->body;
        $this->assertDoesNotMatchRegularExpression('/name="position" value="" required/', $create); // the default fills it on create
    }

    public function test_store_with_every_field_blank_and_defaulted_inserts_default_values(): void
    {
        $this->db->query("CREATE TABLE counters (id INTEGER PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0)");
        $this->assertSame(302, $this->client->postWithToken('/admin/store/counters', ['hits' => ''])->status);
        $this->assertSame(0, (int) $this->db->one('SELECT hits FROM counters WHERE id = 1')['hits']);
    }

    public function test_required_columns_are_marked_and_lockout_warning_shows(): void
    {
        $posts = $this->client->get('/admin/create/posts');
        $this->assertStringContainsString('· required', $posts->body);   // title is NOT NULL, no default
        $this->assertStringContainsString('New posts row', $posts->body);
        $users = $this->client->get('/admin/edit/users/1');
        $this->assertStringContainsString('user:create --admin', $users->body);
        $this->assertStringContainsString('Set by Kip', $users->body);   // edit-only meta aside
        $this->assertStringContainsString('form="kip-row-form"', $users->body); // fixed action bar wiring
    }

    public function test_confirm_shows_a_row_preview_without_sensitive_columns(): void
    {
        $this->db->query("INSERT INTO posts (title, body, created_at) VALUES ('Guarded', 'B', '2026-01-01')");
        $res = $this->client->get('/admin/confirmdelete/posts/1');
        $this->assertStringContainsString('Guarded', $res->body);
        $this->assertStringContainsString('Keep it', $res->body);
    }
}
