<?php // tests/Admin/MailPreviewTest.php
namespace Kip\Tests\Admin;

use Kip\App;
use Kip\Database;
use Kip\Mailer;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class MailPreviewTest extends TestCase
{
    private string $logPath;
    private Database $db;

    protected function setUp(): void
    {
        $this->logPath = tempnam(sys_get_temp_dir(), 'kip-mail-');
    }

    protected function tearDown(): void
    {
        @unlink($this->logPath);
    }

    /** @param array<string, mixed> $over */
    private function client(array $over = []): TestClient
    {
        $app = new App($over + [
            'env' => 'dev',
            'db' => ['dsn' => 'sqlite::memory:'],
            'admin' => ['enabled' => true],
            'mail' => ['transport' => 'log', 'log_path' => $this->logPath, 'from' => 'noreply@localhost'],
            'controller_namespace' => 'Kip\\Tests\\Fixtures\\Controllers\\',
            'views' => dirname(__DIR__) . '/Fixtures/views',
        ]);
        $db = $this->db = $app->container->make(Database::class);
        $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT, is_admin INTEGER NOT NULL DEFAULT 0)');
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('admin@x.com', 'h', 1), ('user@x.com', 'h', 0)");
        return new TestClient($app);
    }

    private function send(string $to, string $subject, string $body): void
    {
        (new Mailer(['transport' => 'log', 'log_path' => $this->logPath]))->send($to, $subject, $body);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $res = $this->client()->get('/admin/mail');
        $this->assertSame(302, $res->status);
        $this->assertSame('/auth/login', $res->headers['Location'] ?? null);
    }

    public function test_non_admin_gets_403(): void
    {
        $this->assertSame(403, $this->client()->actingAs(2)->get('/admin/mail')->status);
    }

    public function test_production_env_returns_404(): void
    {
        $res = $this->client(['env' => 'prod'])->actingAs(1)->get('/admin/mail');
        $this->assertSame(404, $res->status);
        $this->assertStringContainsString("'dev'", $res->body);
    }

    public function test_non_log_transport_returns_404(): void
    {
        $res = $this->client(['mail' => ['transport' => 'smtp', 'host' => 'localhost']])->actingAs(1)->get('/admin/mail');
        $this->assertSame(404, $res->status);
    }

    /** @return array<string, array{string}> */
    public static function publicBaseUrls(): array
    {
        return [
            'real domain' => ['https://example.com'],
            'lookalike' => ['https://localhost.example.com'],
            'public ip' => ['http://203.0.113.9'],
            'lan ip' => ['http://192.168.1.20:8080'],
            'public ipv6' => ['http://[2001:db8::1]:8080'],
            'suffix without a dot' => ['https://notlocalhost'],
            'test as a middle label' => ['https://blog.test.example.com'],
            'no host' => ['not a url'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicBaseUrls')]
    public function test_a_public_base_url_returns_404_even_on_dev(string $baseUrl): void
    {
        $this->send('a@x.com', 'Reset your password', 'http://localhost/auth/reset/tok');
        $res = $this->client(['base_url' => $baseUrl])->actingAs(1)->get('/admin/mail');
        $this->assertSame(404, $res->status);
        $this->assertStringNotContainsString('auth/reset/tok', $res->body);
        $this->assertStringContainsString('base_url', $res->body);
        // the sidebar shares mailLogPath(), so the link goes too
        $this->assertStringNotContainsString('href="/admin/mail"', $this->client(['base_url' => $baseUrl])->actingAs(1)->get('/admin')->body);
    }

    /** @return array<string, array{string}> */
    public static function localBaseUrls(): array
    {
        return [
            'localhost' => ['http://localhost:8080'],
            'loopback v4' => ['http://127.0.0.1:8000'],
            'loopback v6' => ['http://[::1]:8080'],
            'dot localhost' => ['http://blog.localhost'],
            'dot test' => ['https://blog.test'],
            'uppercase' => ['http://LOCALHOST'],
            'loopback v4 range' => ['http://127.10.0.1:8000'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('localBaseUrls')]
    public function test_a_local_base_url_shows_the_preview(string $baseUrl): void
    {
        $this->assertSame(200, $this->client(['base_url' => $baseUrl])->actingAs(1)->get('/admin/mail')->status);
    }

    public function test_messages_show_newest_first_with_recipient_and_subject(): void
    {
        $this->send('a@example.com', 'First', 'one');
        $this->send('b@example.com', 'Second', 'two');
        $res = $this->client()->actingAs(1)->get('/admin/mail');
        $this->assertSame(200, $res->status);
        $this->assertLessThan(strpos($res->body, 'First'), strpos($res->body, 'Second'));
        $this->assertStringContainsString('b@example.com', $res->body);
    }

    public function test_page_warns_that_its_links_are_live_even_when_empty(): void
    {
        unlink($this->logPath); // the warning is about the page existing, not about what it holds
        $res = $this->client()->actingAs(1)->get('/admin/mail');
        $this->assertStringContainsString('<p class="kip-warn" role="note"><strong>These links are live.</strong>', $res->body);
        $this->assertStringContainsString("set that user's password", $res->body);
    }

    public function test_empty_or_missing_log_says_so(): void
    {
        unlink($this->logPath);
        $res = $this->client()->actingAs(1)->get('/admin/mail');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('No mail has been sent yet.', $res->body);
    }

    public function test_empty_log_file_says_so(): void
    {
        file_put_contents($this->logPath, '');
        $res = $this->client()->actingAs(1)->get('/admin/mail');
        $this->assertStringContainsString('No mail has been sent yet.', $res->body);
    }

    public function test_a_write_in_progress_is_not_shown(): void
    {
        $this->send('a@example.com', 'Done', 'complete');
        file_put_contents($this->logPath, "To: b@example.com\r\nSubject: Half\r\n\r\npart", FILE_APPEND);
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('Done', $body);
        $this->assertStringNotContainsString('Half', $body);
    }

    public function test_link_stops_before_trailing_punctuation(): void
    {
        $this->send('a@example.com', 'Reset', "Open it (https://example.com/auth/reset/t1). Or https://example.com/a, then stop.");
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('href="https://example.com/auth/reset/t1"', $body);
        $this->assertStringContainsString('href="https://example.com/a"', $body);
    }

    public function test_an_html_message_shows_its_plain_part_decoded_with_live_links(): void
    {
        (new Mailer(['transport' => 'log', 'log_path' => $this->logPath]))
            ->send('a@example.com', 'Reset', 'Open https://example.com/auth/reset/t2 to reset.', [], '<p><b>HTML</b> part</p>');
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('href="https://example.com/auth/reset/t2"', $body);
        $this->assertStringContainsString('to reset.', $body);
        $this->assertStringNotContainsString('Content-Transfer-Encoding', $body);
        $this->assertStringNotContainsString('HTML</b>', $body, 'the HTML part is never rendered as markup');
    }

    public function test_an_html_message_with_non_ascii_text_shows_it_decoded(): void
    {
        (new Mailer(['transport' => 'log', 'log_path' => $this->logPath]))
            ->send('a@example.com', 'Hola', 'Café crème, señor: ✓', [], '<p>Café</p>');
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('Café crème, señor: ✓', $body);
    }

    public function test_an_encoded_non_ascii_subject_is_shown_decoded(): void
    {
        $subject = str_repeat('Réinitialiser ✓ ', 8);
        (new Mailer(['transport' => 'log', 'log_path' => $this->logPath]))->send('a@example.com', $subject, 'Body');
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString(trim($subject), $body);
        $this->assertStringNotContainsString('=?UTF-8?B?', $body);
    }

    public function test_a_subject_mixing_plain_and_encoded_words_is_shown_exactly_as_sent(): void
    {
        $subject = 'Grüße  from Köln, a long greeting for ' . str_repeat('Zoë and Chloé ', 6) . 'end';
        (new Mailer(['transport' => 'log', 'log_path' => $this->logPath]))->send('a@example.com', $subject, 'Body');
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString(htmlspecialchars($subject), $body);
    }

    public function test_subject_and_body_are_escaped(): void
    {
        $this->send('a@example.com', '<img src=x onerror=alert(1)>', "<script>alert(2)</script>");
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringNotContainsString('<img src=x', $body);
        $this->assertStringNotContainsString('<script>alert(2)', $body);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $body);
    }

    public function test_only_http_links_become_anchors(): void
    {
        $this->send('a@example.com', 'Reset', "Reset: http://localhost:8080/auth/reset/abc123?x=1&y=2\njavascript:alert(1)\nhttps://example.com/\"onmouseover=x");
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('<a href="http://localhost:8080/auth/reset/abc123?x=1&amp;y=2">', $body);
        $this->assertStringNotContainsString('href="javascript:', $body);
        $this->assertStringNotContainsString('"onmouseover', $body);
    }

    public function test_reads_only_the_tail_of_a_large_log(): void
    {
        $this->send('old@example.com', 'Ancient', str_repeat('x', 2 * 1024 * 1024));
        $this->send('new@example.com', 'Recent', 'fresh');
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('Recent', $body);
        $this->assertStringNotContainsString('Ancient', $body);
    }

    public function test_shows_at_most_fifty_messages(): void
    {
        for ($i = 1; $i <= 55; $i++) {
            $this->send('a@example.com', "Message {$i}.", 'b');
        }
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('Message 55.', $body);
        $this->assertStringContainsString('Message 6.', $body);
        $this->assertStringNotContainsString('Message 5.', $body);
    }

    public function test_query_string_cannot_choose_the_file(): void
    {
        $canary = tempnam(sys_get_temp_dir(), 'kip-canary-');
        file_put_contents($canary, "To: x@example.com\r\nSubject: KIP-CANARY-7f3a\r\n\r\nKIP-CANARY-7f3a\r\n----\r\n");
        try {
            $this->send('a@example.com', 'Mine', 'b');
            $body = $this->client()->actingAs(1)->get('/admin/mail', ['path' => $canary, 'log_path' => $canary, 'file' => $canary])->body;
            $this->assertStringContainsString('Mine', $body);
            $this->assertStringNotContainsString('KIP-CANARY-7f3a', $body);
        } finally {
            @unlink($canary);
        }
    }

    public function test_invalid_utf8_is_replaced_and_the_valid_text_still_shows(): void
    {
        $this->send('a@example.com', "Caf\xC3 subject", "visible \xC3 text and caf\xC3\xA9");
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('visible', $body);
        $this->assertStringContainsString('subject', $body);
        $this->assertStringContainsString("caf\u{E9}", $body);
        $this->assertStringContainsString("\u{FFFD}", $body);
    }

    public function test_older_messages_note_is_absent_for_exactly_fifty_messages(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->send('a@example.com', "Exact {$i}.", 'b');
        }
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('Exact 0.', $body);
        $this->assertStringNotContainsString('Older messages stay in the file', $body);
    }

    public function test_older_messages_note_appears_beyond_fifty_messages(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->send('a@example.com', "Over {$i}.", 'b');
        }
        $this->assertStringContainsString('Older messages stay in the file', $this->client()->actingAs(1)->get('/admin/mail')->body);
    }

    public function test_older_messages_note_appears_when_the_tail_was_truncated(): void
    {
        $this->send('old@example.com', 'Ancient', str_repeat('x', 2 * 1024 * 1024));
        $this->send('new@example.com', 'Recent', 'fresh');
        $this->send('new@example.com', 'Newer', 'fresh');
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString('Newer', $body);
        $this->assertStringContainsString('Older messages stay in the file', $body);
    }

    public function test_a_single_message_over_the_window_gets_a_true_empty_state(): void
    {
        $this->send('a@example.com', 'Huge', str_repeat('x', 2 * 1024 * 1024));
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringNotContainsString('No mail has been sent yet.', $body);
        $this->assertStringContainsString('The newest message is larger than the 1 MiB preview window. Read the log file directly.', $body);
    }

    public function test_scrubber_replaces_overlong_and_surrogate_sequences(): void
    {
        $this->send('a@example.com', "Over\xC0\x80long and sur\xED\xA0\x80rogate", "keep \xC0\x80 this \xED\xA0\x80 text");
        $body = $this->client()->actingAs(1)->get('/admin/mail')->body;
        $this->assertStringContainsString("keep \u{FFFD}\u{FFFD} this \u{FFFD}\u{FFFD}\u{FFFD} text", $body);
        $this->assertStringContainsString("Over\u{FFFD}\u{FFFD}long and sur\u{FFFD}\u{FFFD}\u{FFFD}rogate", $body);
    }

    public function test_mail_page_runs_the_same_queries_as_the_admin_index(): void
    {
        $this->send('a@example.com', 'Q', 'b');
        $client = $this->client()->actingAs(1);
        $count = function (string $path) use ($client): int {
            $n = 0;
            $this->db->onQuery(function (string $q) use (&$n): void { $n++; });
            $res = $client->get($path);
            $this->db->onQuery(fn () => null);
            $this->assertSame(200, $res->status);
            return $n;
        };
        $index = $count('/admin');
        $mail = $count('/admin/mail');
        $this->assertGreaterThan(0, $index);
        $this->assertSame($index, $mail);
    }

    public function test_sidebar_links_to_it_only_when_available(): void
    {
        $this->assertStringContainsString('href="/admin/mail"', $this->client()->actingAs(1)->get('/admin')->body);
        $this->assertStringNotContainsString('href="/admin/mail"', $this->client(['env' => 'prod'])->actingAs(1)->get('/admin')->body);
    }
}
