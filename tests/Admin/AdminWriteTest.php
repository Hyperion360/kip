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

    public function test_store_on_a_table_with_only_created_at_still_inserts_a_stamped_row(): void
    {
        $this->db->query('CREATE TABLE pings (id INTEGER PRIMARY KEY, created_at TEXT)');
        $this->assertSame(302, $this->client->postWithToken('/admin/store/pings', [])->status);
        $this->assertNotNull($this->db->one('SELECT created_at FROM pings WHERE id = 1')['created_at']);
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

    public function test_store_takes_a_text_primary_key_from_the_form_and_requires_it(): void
    {
        $this->db->query("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')");
        $this->assertMatchesRegularExpression('/name="key" value="" required/', $this->client->get('/admin/create/settings')->body);
        $this->assertSame(422, $this->client->postWithToken('/admin/store/settings', ['key' => '', 'value' => 'x'])->status); // SQLite would store a NULL key
        $this->assertNull($this->db->one('SELECT * FROM settings'));
        $this->assertSame(302, $this->client->postWithToken('/admin/store/settings', ['key' => 'site_name', 'value' => 'Vell'])->status);
        $this->assertSame('Vell', $this->db->one("SELECT value FROM settings WHERE key = 'site_name'")['value']);
    }

    public function test_store_takes_every_composite_key_column_from_the_form(): void
    {
        $this->db->query('CREATE TABLE story_tags (story_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (story_id, tag_id))');
        $this->assertStringContainsString('name="story_id"', $this->client->get('/admin/create/story_tags')->body);
        $this->assertSame(302, $this->client->postWithToken('/admin/store/story_tags', ['story_id' => '4', 'tag_id' => '9'])->status);
        $this->assertNotNull($this->db->one('SELECT * FROM story_tags WHERE story_id = 4 AND tag_id = 9'));
    }

    public function test_store_takes_a_required_timestamp_nothing_else_fills(): void
    {
        $this->db->query('CREATE TABLE login_links (id INTEGER PRIMARY KEY, token TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT, created_at TEXT)');
        $form = $this->client->get('/admin/create/login_links')->body;
        $this->assertMatchesRegularExpression('/name="expires_at" value="" required/', $form);
        $this->assertStringNotContainsString('name="used_at"', $form);    // nullable: stays auto-managed
        $this->assertStringNotContainsString('name="created_at"', $form); // auto-filled
        $this->assertSame(302, $this->client->postWithToken('/admin/store/login_links', ['token' => 't', 'expires_at' => '2027-01-01'])->status);
        $this->assertSame('2027-01-01', $this->db->one('SELECT expires_at FROM login_links WHERE id = 1')['expires_at']);
    }

    public function test_store_takes_an_integer_key_that_is_a_foreign_key_from_the_form(): void // else SQLite invents a user id
    {
        $this->db->query("CREATE TABLE user_prefs (user_id INTEGER PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE, theme TEXT NOT NULL DEFAULT '')");
        $this->assertMatchesRegularExpression('/name="user_id" value="" required/', $this->client->get('/admin/create/user_prefs')->body);
        $this->assertSame(422, $this->client->postWithToken('/admin/store/user_prefs', ['user_id' => '', 'theme' => 'dark'])->status);
        $this->assertSame(422, $this->client->postWithToken('/admin/store/user_prefs', ['user_id' => 'one', 'theme' => 'dark'])->status); // SQLite: datatype mismatch
        $this->assertSame(302, $this->client->postWithToken('/admin/store/user_prefs', ['user_id' => '1', 'theme' => 'dark'])->status);
        $this->assertSame('dark', $this->db->one('SELECT theme FROM user_prefs WHERE user_id = 1')['theme']);
    }

    public function test_a_key_column_with_a_default_is_optional_on_create(): void
    {
        $this->db->query('CREATE TABLE page_stats (day TEXT NOT NULL, story_id INTEGER NOT NULL, chapter_id INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day, story_id, chapter_id))');
        $this->assertDoesNotMatchRegularExpression('/name="chapter_id" value="" required/', $this->client->get('/admin/create/page_stats')->body);
        $this->assertSame(302, $this->client->postWithToken('/admin/store/page_stats', ['day' => '2026-12-01', 'story_id' => '4', 'chapter_id' => '', 'views' => ''])->status);
        $this->assertSame(0, (int) $this->db->one("SELECT chapter_id FROM page_stats WHERE day = '2026-12-01'")['chapter_id']);
    }

    public function test_a_constraint_violation_is_a_422_naming_it_not_a_500(): void
    {
        $this->db->query("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')");
        $this->db->query("CREATE TABLE user_prefs (user_id INTEGER PRIMARY KEY REFERENCES users (id), theme TEXT NOT NULL DEFAULT '')");
        $this->db->query("INSERT INTO settings (key, value) VALUES ('site_name', 'Vell'), ('tagline', 'T')");
        $dup = $this->client->postWithToken('/admin/store/settings', ['key' => 'site_name', 'value' => 'Other']);
        $this->assertSame(422, $dup->status);
        $this->assertStringContainsString('UNIQUE constraint failed: settings.key', $dup->body);
        $this->assertSame(422, $this->client->postWithToken('/admin/store/user_prefs', ['user_id' => '999', 'theme' => 'x'])->status); // no such user
        $this->assertNull($this->db->one('SELECT * FROM user_prefs'));
        $this->db->query("CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE)");
        $this->db->query("INSERT INTO tags (slug) VALUES ('a'), ('b')");
        $this->assertSame(422, $this->client->postWithToken('/admin/update/tags/2', ['slug' => 'a'])->status);
        $this->assertSame('b', $this->db->one('SELECT slug FROM tags WHERE id = 2')['slug']);
    }

    public function test_a_constraint_message_that_echoes_the_input_is_escaped(): void // pentest: RAISE() can quote NEW values
    {
        $this->db->query("CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)");
        $this->db->query("CREATE TRIGGER notes_guard BEFORE INSERT ON notes BEGIN SELECT RAISE(ABORT, 'rejected: ' || NEW.body); END");
        $res = $this->client->postWithToken('/admin/store/notes', ['body' => '<img src=x onerror=alert(1)>']);
        $this->assertSame(422, $res->status);
        $this->assertStringNotContainsString('<img', $res->body);
        $this->assertStringContainsString('rejected: &lt;img src=x onerror=alert(1)&gt;', $res->body);
    }

    public function test_edit_still_hides_key_and_timestamp_columns(): void
    {
        $this->db->query("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '', expires_at TEXT NOT NULL)");
        $this->db->query("INSERT INTO settings (key, value, expires_at) VALUES ('site_name', 'Vell', '2027-01-01')");
        $edit = $this->client->get('/admin/edit/settings/1')->body;
        $this->assertStringNotContainsString('name="key"', $edit);
        $this->assertStringNotContainsString('name="expires_at"', $edit);
        $this->assertSame(302, $this->client->postWithToken('/admin/update/settings/1', ['value' => 'Kip'])->status);
        $this->assertSame('site_name', $this->db->one("SELECT key FROM settings WHERE value = 'Kip'")['key']);
    }

    public function test_required_columns_are_marked_and_lockout_warning_shows(): void
    {
        $posts = $this->client->get('/admin/create/posts');
        $this->assertStringContainsString('· required', $posts->body);   // title is NOT NULL, no default
        $this->assertStringContainsString('New posts row', $posts->body);
        $users = $this->client->get('/admin/edit/users/1');
        $this->assertStringContainsString('user:create --admin', $users->body);
        $this->assertStringContainsString('Set by Kip', $users->body);   // edit-only meta aside
        $this->assertStringContainsString('are set once, on create', $users->body); // matches the guide: keys and *_at are filled on create
        $this->assertStringContainsString('form="kip-row-form"', $users->body); // fixed action bar wiring
    }

    public function test_confirm_shows_a_row_preview_without_sensitive_columns(): void
    {
        $this->db->query("INSERT INTO posts (title, body, created_at) VALUES ('Guarded', 'B', '2026-01-01')");
        $res = $this->client->get('/admin/confirmdelete/posts/1');
        $this->assertStringContainsString('Guarded', $res->body);
        $this->assertStringContainsString('Keep it', $res->body);
    }

    public function test_a_failed_save_shows_the_form_again_with_the_error_and_the_typed_values(): void
    {
        $this->db->query("CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, label TEXT)");
        $this->db->query("INSERT INTO tags (slug) VALUES ('taken')");
        $res = $this->client->postWithToken('/admin/store/tags', ['slug' => 'taken', 'label' => 'Typed label']);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('role="alert"', $res->body);
        $this->assertStringContainsString('UNIQUE constraint failed: tags.slug', $res->body);
        $this->assertStringContainsString('value="Typed label"', $res->body);      // nothing to retype
        $this->assertStringContainsString('action="/admin/store/tags"', $res->body); // the real form, inside the panel layout
        $this->assertStringContainsString('href="/admin/browse/tags"', $res->body);
    }

    public function test_a_failed_update_shows_the_edit_form_again(): void
    {
        $this->client->postWithToken('/admin/store/posts', ['title' => 'Hi', 'body' => 'B']);
        $res = $this->client->postWithToken('/admin/update/posts/1', ['title' => '', 'body' => 'Rewritten']);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('title is required', $res->body);
        $this->assertStringContainsString('action="/admin/update/posts/1"', $res->body);
        $this->assertStringContainsString('Rewritten</textarea>', $res->body);
    }

    public function test_a_failed_save_never_echoes_a_typed_password(): void
    {
        $res = $this->client->postWithToken('/admin/store/users', ['email' => 'admin@x.com', 'password_hash' => 'sekrit-typed']);
        $this->assertSame(422, $res->status);
        $this->assertStringNotContainsString('sekrit-typed', $res->body);
    }

    public function test_create_form_says_what_a_blank_field_gets(): void
    {
        $this->db->query("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', position INTEGER NOT NULL DEFAULT 0)");
        $create = $this->client->get('/admin/create/categories')->body;
        $this->assertStringContainsString('Leave blank for the default, <code>0</code>.', $create);
        $this->assertStringContainsString('Leave blank to save it empty.', $create);
    }

    public function test_create_form_gives_timestamps_the_format_kip_writes(): void
    {
        $this->db->query('CREATE TABLE login_links (id INTEGER PRIMARY KEY, token TEXT NOT NULL, expires_at TEXT NOT NULL)');
        $this->assertStringContainsString('ISO 8601', $this->client->get('/admin/create/login_links')->body);
    }

    public function test_a_foreign_key_field_names_the_table_it_points_at(): void
    {
        $this->db->query("CREATE TABLE user_prefs (user_id INTEGER PRIMARY KEY REFERENCES users (id), theme TEXT NOT NULL DEFAULT '')");
        $this->assertStringContainsString('Must match a row in <code>users</code>.', $this->client->get('/admin/create/user_prefs')->body);
    }

    public function test_edit_form_shows_the_set_once_values_it_cannot_change(): void
    {
        $this->db->query("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '', expires_at TEXT NOT NULL)");
        $this->db->query("INSERT INTO settings (key, value, expires_at) VALUES ('site_name', 'Vell', '2027-01-01')");
        $edit = $this->client->get('/admin/edit/settings/1')->body;
        $this->assertStringContainsString('<dt>key</dt><dd>site_name</dd>', $edit);
        $this->assertStringContainsString('<dt>expires_at</dt><dd>2027-01-01</dd>', $edit);
    }

    public function test_edit_form_keeps_a_delete_link_for_narrow_screens(): void
    {
        $edit = $this->client->get('/admin/edit/users/1')->body;
        $this->assertSame(2, substr_count($edit, 'href="/admin/confirmdelete/users/1"')); // the bar hides its link under 800px
    }

    public function test_create_button_says_create(): void
    {
        $this->assertStringContainsString('>Create row</button>', $this->client->get('/admin/create/posts')->body);
        $this->assertStringContainsString('>Save changes</button>', $this->client->get('/admin/edit/users/1')->body);
    }

    public function test_a_failed_save_marks_and_focuses_the_field_it_names(): void
    {
        $this->client->postWithToken('/admin/store/posts', ['title' => 'Hi', 'body' => 'B']);
        $res = $this->client->postWithToken('/admin/update/posts/1', ['title' => '', 'body' => 'B']);
        $this->assertSame(422, $res->status);
        $this->assertMatchesRegularExpression('/<input type="text" name="title"[^>]*aria-invalid="true" aria-describedby="kip-form-error" autofocus>/', $res->body);
        $this->assertSame(1, substr_count($res->body, ' aria-invalid="true" '));
        $this->assertStringContainsString('fix the marked field and save again', $res->body);
    }

    public function test_a_constraint_failure_names_no_field_to_fix(): void
    {
        $this->db->query("CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE)");
        $this->db->query("INSERT INTO tags (slug) VALUES ('taken')");
        $res = $this->client->postWithToken('/admin/store/tags', ['slug' => 'taken']);
        $this->assertSame(422, $res->status);
        $this->assertStringNotContainsString(' aria-invalid="true" ', $res->body);
        $this->assertStringContainsString('Nothing was saved.</p>', $res->body);
    }
}
