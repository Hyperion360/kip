<?php // tests/Admin/AdminFailedSaveTest.php
namespace Kip\Tests\Admin;
use Kip\App;
use Kip\Database;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The form a failed store or update shows again. */
final class AdminFailedSaveTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $app = new App([
            'env' => 'dev',
            'db' => ['dsn' => 'sqlite::memory:'],
            'admin' => ['enabled' => true],
            'controller_namespace' => 'Kip\\Tests\\Fixtures\\Controllers\\',
            'views' => dirname(__DIR__) . '/Fixtures/views',
        ]);
        $db = $app->container->make(Database::class);
        $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT, is_admin INTEGER NOT NULL DEFAULT 0)');
        $db->query('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, body TEXT, created_at TEXT)');
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('admin@x.com', 'ORIGINALHASH', 1)");
        $db->query("INSERT INTO posts (title, body) VALUES ('Hi', 'B')");
        $this->client = (new TestClient($app))->actingAs(1);
    }

    public function test_theme_toggle_on_a_failed_save_returns_to_the_form_not_the_post_route(): void
    {
        $store = $this->client->postWithToken('/admin/store/posts', ['title' => '', 'body' => 'B']);
        $this->assertSame(422, $store->status);
        $this->assertStringContainsString('name="back" value="/admin/create/posts"', $store->body);

        $update = $this->client->postWithToken('/admin/update/posts/1', ['title' => '', 'body' => 'B']);
        $this->assertSame(422, $update->status);
        $this->assertStringContainsString('name="back" value="/admin/edit/posts/1"', $update->body);
    }

    public function test_the_error_and_the_advice_after_it_read_as_two_sentences(): void
    {
        $res = $this->client->postWithToken('/admin/store/posts', ['title' => '', 'body' => 'B']);
        $this->assertStringContainsString('title is required. Nothing was saved;', $res->body);
    }

    public function test_the_page_title_says_the_save_failed(): void
    {
        $res = $this->client->postWithToken('/admin/update/posts/1', ['title' => '', 'body' => 'B']);
        $this->assertStringContainsString('<title>Not saved: Edit posts row 1</title>', $res->body);
        $this->assertStringContainsString('<title>Edit posts row 1</title>', $this->client->get('/admin/edit/posts/1')->body);
    }
}
