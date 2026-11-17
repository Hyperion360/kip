<?php // tests/Admin/AdminThemeTest.php
namespace Kip\Tests\Admin;
use Kip\App;
use Kip\Database;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/**
 * POST /admin/theme: the zero-JS appearance switch. Value whitelist, return-path
 * whitelist, CSRF, and the cookie contract (auto = cleared, forced = one year).
 */
final class AdminThemeTest extends TestCase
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
        $this->db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('admin@x.com', 'h', 1)");
        $this->client = (new TestClient($this->app))->actingAs(1);
    }

    public function test_post_sets_cookie_and_redirects_back(): void
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'dark', 'back' => '/admin/browse/posts']);
        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/browse/posts', $res->headers['Location'] ?? null);
        $this->assertStringContainsString('kip_theme=dark', $res->headers['Set-Cookie'] ?? '');
        $this->assertStringContainsString('SameSite=Lax; HttpOnly', $res->headers['Set-Cookie'] ?? '');
    }

    public function test_https_request_sets_a_secure_theme_cookie(): void
    {
        $this->client->secure(true);
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'dark', 'back' => '/admin']);
        $this->assertStringEndsWith('; SameSite=Lax; HttpOnly; Secure', $res->headers['Set-Cookie'] ?? '');
    }

    public function test_auto_clears_the_cookie(): void
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'auto', 'back' => '/admin']);
        $this->assertSame(302, $res->status);
        $this->assertStringContainsString('kip_theme=;', $res->headers['Set-Cookie'] ?? '');
        $this->assertStringContainsString('Path=/;', $res->headers['Set-Cookie'] ?? '');
        $this->assertStringContainsString('Max-Age=0', $res->headers['Set-Cookie'] ?? '');
    }

    public function test_back_query_string_on_the_bare_admin_path_is_preserved(): void
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'dark', 'back' => '/admin?qa=themeprobe']);
        $this->assertSame(302, $res->status);
        $this->assertSame('/admin?qa=themeprobe', $res->headers['Location'] ?? null);
    }

    public function test_back_with_dot_segments_falls_back(): void // /admin/../x would normalize outside the panel
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'dark', 'back' => '/admin/../public/secret']);
        $this->assertSame(302, $res->status);
        $this->assertSame('/admin', $res->headers['Location'] ?? null);
    }

    public function test_theme_cookie_is_scoped_to_the_site_root(): void
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'dark', 'back' => '/admin']);
        $cookie = $res->headers['Set-Cookie'] ?? '';
        $this->assertStringContainsString('Path=/;', $cookie); // site-wide on purpose: one preference shared with the theme-aware public site
        $this->assertStringNotContainsString('Path=;', $cookie);
    }

    public function test_theme_round_trip_renders_data_theme_without_planting_the_cookie(): void
    {
        // End-to-end: the POST's Set-Cookie must actually reach the next GET, so a
        // renamed or re-attributed cookie cannot pass the whole suite silently.
        $this->client->postWithToken('/admin/theme', ['theme' => 'dark', 'back' => '/admin']);
        $this->assertStringContainsString('<html lang="en" data-theme="dark">', $this->client->get('/admin')->body);
    }

    public function test_invalid_value_and_offsite_back_fall_back_safely(): void
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'neon', 'back' => 'https://evil.example/']);
        $this->assertSame(302, $res->status);
        $this->assertSame('/admin', $res->headers['Location'] ?? null);
        $this->assertStringContainsString('Max-Age=0', $res->headers['Set-Cookie'] ?? '');
    }

    public function test_back_with_control_bytes_falls_back_not_500s(): void
    {
        $res = $this->client->postWithToken('/admin/theme', ['theme' => 'light', 'back' => "/admin\r\nSet-Cookie: x=1"]);
        $this->assertSame(302, $res->status);
        $this->assertSame('/admin', $res->headers['Location'] ?? null);
    }

    public function test_theme_without_token_is_403_for_an_admin(): void
    {
        $this->assertSame(403, $this->client->post('/admin/theme', ['theme' => 'dark'])->status);
    }

    public function test_guest_is_redirected_not_answered(): void
    {
        $this->assertSame(302, (new TestClient($this->app))->post('/admin/theme', ['theme' => 'dark'])->status);
    }

    /** @return list<array{0: string, 1: ?string}> */
    public static function siteCookies(): array
    {
        return [['night', 'dark'], ['dark', 'dark'], ['paper', 'light'], ['sepia', 'light'], ['light', 'light'], ['auto', null], ['neon', null]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('siteCookies')]
    public function test_host_site_theme_cookie_is_the_fallback(string $site, ?string $expect): void
    {
        $this->client->cookie('theme', $site);
        $html = $this->client->get('/admin')->body;
        $expect === null
            ? $this->assertStringContainsString('<html lang="en">', $html)
            : $this->assertStringContainsString('<html lang="en" data-theme="' . $expect . '">', $html);
    }

    public function test_panel_cookie_beats_the_host_site_cookie(): void
    {
        $this->client->cookie('theme', 'night');
        $this->client->cookie('kip_theme', 'light');
        $this->assertStringContainsString('<html lang="en" data-theme="light">', $this->client->get('/admin')->body);
    }
}
