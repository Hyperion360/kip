<?php // tests/Skeleton/NavTest.php
namespace Kip\Tests\Skeleton;

use Kip\App;
use Kip\Database;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/skeleton/app/src/Controllers/HomeController.php';

// Regression: ISSUE-002: the skeleton nav was static (Home + Log in), so a
// logged-in admin had no visible path to the panel, logs viewer, or SQL
// browser, and saw "Log in" forever. Found by Danilo testing the skeleton
// live, 2026-09-30.
final class NavTest extends TestCase
{
    private App $app;
    private Database $db;
    private TestClient $client;

    protected function setUp(): void
    {
        $this->app = new App([
            'env' => 'dev',
            'db' => ['dsn' => 'sqlite::memory:'],
            'controller_namespace' => 'App\\Controllers\\',
            'views' => dirname(__DIR__, 2) . '/skeleton/app/views',
        ]);
        $this->db = $this->app->container->make(Database::class);
        (require dirname(__DIR__, 2) . '/skeleton/app/migrations/001_create_users.php')->up($this->db);
        (require dirname(__DIR__, 2) . '/skeleton/app/migrations/003_add_users_is_admin.php')->up($this->db);
        $this->db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('root@x.com', 'h', 1)");
        $this->db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('plain@x.com', 'h', 0)");
        $this->client = new TestClient($this->app);
    }

    public function test_guest_nav_shows_login_and_no_admin_link(): void
    {
        $body = $this->client->get('/')->body;
        $this->assertStringContainsString('href="/auth/login"', $body);
        $this->assertStringNotContainsString('href="/admin"', $body);
        $this->assertStringNotContainsString('Log out', $body);
    }

    public function test_admin_nav_shows_admin_link_and_logout(): void
    {
        $this->client->actingAs(1);
        $body = $this->client->get('/')->body;
        $this->assertStringContainsString('href="/admin"', $body);
        $this->assertStringContainsString('Log out', $body);
        $this->assertStringNotContainsString('href="/auth/login"', $body);
    }

    public function test_plain_user_nav_shows_logout_without_admin_link(): void
    {
        $this->client->actingAs(2);
        $body = $this->client->get('/')->body;
        $this->assertStringContainsString('Log out', $body);
        $this->assertStringNotContainsString('href="/admin"', $body);
    }

    /** @return array<string, array{string}> */
    public static function malformedAdminValues(): array
    {
        return ["'1x'" => ["'1x'"], "'true'" => ["'true'"], '1.9' => ['1.9']];
    }

    /**
     * The link follows the admin gate's rule (exactly 1), so it never offers a panel
     * that answers 403. The migration's CHECK refuses these values, so the test
     * swaps in an unchecked column, the shape of an app made before the CHECK.
     */
    #[DataProvider('malformedAdminValues')]
    public function test_a_malformed_is_admin_value_shows_no_admin_link(string $literal): void
    {
        $this->db->query('ALTER TABLE users DROP COLUMN is_admin');
        $this->db->query('ALTER TABLE users ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0');
        $this->db->query("UPDATE users SET is_admin = $literal WHERE id = 1");
        $this->client->actingAs(1);
        $body = $this->client->get('/')->body;
        $this->assertStringContainsString('Log out', $body);
        $this->assertStringNotContainsString('href="/admin"', $body);
    }

    /** The home page points newcomers at the tutorial, the example app, and a full product built on Kip. */
    public function test_home_links_the_tutorial_example_app_and_kiption(): void
    {
        $body = $this->client->get('/')->body;
        $this->assertStringContainsString('https://github.com/Hyperion360/kip/blob/main/docs/tutorial.md', $body);
        $this->assertStringContainsString('https://github.com/Hyperion360/kip/tree/main/examples/blog', $body);
        $this->assertStringContainsString('https://github.com/Hyperion360/kiption', $body);
    }
}
