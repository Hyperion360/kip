<?php // tests/MailerTest.php
namespace Kip\Tests;
use Kip\Mailer;
use PHPUnit\Framework\TestCase;

final class MailerTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        $this->log = tempnam(sys_get_temp_dir(), 'kipmail');
    }

    protected function tearDown(): void { @unlink($this->log); }

    public function test_log_transport_writes_message(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Hello', 'Body line');
        $out = file_get_contents($this->log);
        $this->assertStringContainsString('To: you@example.com', $out);
        $this->assertStringContainsString('Subject: Hello', $out);
        $this->assertStringContainsString('Body line', $out);
    }

    public function test_header_injection_is_stripped(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send("you@example.com\r\nBcc: victim@example.com", "Hi\nX-Evil: 1", 'B');
        $out = file_get_contents($this->log);
        // line() maps \r→'', \n→' ', ':'→''. The payload survives only as inert
        // words INSIDE the To/Subject values, never as new header lines.
        $this->assertStringNotContainsString('Bcc:', $out);
        $this->assertStringNotContainsString("\nX-Evil", $out);
        $this->assertStringContainsString('To: you@example.com Bcc victim@example.com', $out);
    }

    public function test_unknown_transport_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        (new Mailer(['transport' => 'pigeon']))->send('a@b.c', 's', 'b');
    }

    public function test_default_transport_is_log(): void
    {
        $m = new Mailer(['log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'S', 'B');
        $this->assertStringContainsString('To: you@example.com', (string) file_get_contents($this->log));
    }

    public function test_unwritable_log_path_throws(): void // silent mail loss is worse than a visible failure
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => '/nonexistent-dir/kip-mail.log', 'from' => 'noreply@kip.test']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not write mail');
        @$m->send('you@example.com', 'S', 'B'); // the stream warning is expected; the throw is the contract
    }

    public function test_html_is_sent_as_a_multipart_alternative(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Hello', 'Plain body', [], '<p>HTML body</p>');
        $out = (string) file_get_contents($this->log);
        $this->assertStringContainsString('Content-Type: multipart/alternative; boundary="', $out);
        $this->assertStringContainsString('Content-Type: text/plain; charset=utf-8', $out);
        $this->assertStringContainsString('Content-Type: text/html; charset=utf-8', $out);
        preg_match_all('~Content-Transfer-Encoding: base64\r\n\r\n(.*?)\r\n--~s', $out, $found);
        $parts = array_map(static fn(string $b): string => (string) base64_decode((string) preg_replace('/\s+/', '', $b), true), $found[1]);
        $this->assertContains('Plain body', $parts);
        $this->assertContains('<p>HTML body</p>', $parts);
    }

    public function test_extra_headers_are_added(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Hello', 'Body', [
            'List-Unsubscribe' => '<https://kip.test/u/abc>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
        $out = (string) file_get_contents($this->log);
        $this->assertStringContainsString("List-Unsubscribe: <https://kip.test/u/abc>\r\n", $out);
        $this->assertStringContainsString("List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n", $out);
    }

    public function test_an_extra_header_cannot_inject_a_line_and_core_headers_are_closed(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Hello', 'Body', ['List-Unsubscribe' => "<https://kip.test/u>\r\nBcc: victim@example.com"]);
        $out = (string) file_get_contents($this->log);
        $this->assertStringNotContainsString("\nBcc:", $out);
        $this->assertStringNotContainsString("\r\nBcc:", $out);
        $this->expectException(\InvalidArgumentException::class);
        $m->send('you@example.com', 'Hello', 'Body', ['From' => 'evil@example.test']);
    }

    /** Only the To address gets an SMTP RCPT, so a Cc or Bcc header would leak an address it never delivers to. */
    public function test_recipient_and_body_headers_are_refused_as_extra_headers(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        foreach (['Cc', 'BCC', 'Content-Disposition', 'content-id'] as $name) {
            try {
                $m->send('you@example.com', 'Hello', 'Body', [$name => 'x@example.test']);
                $this->fail("{$name} was accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
        $this->assertSame('', (string) file_get_contents($this->log), 'a refused header sends nothing');
    }

    public function test_a_malformed_header_name_is_refused(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        foreach (['X Bad', 'X-Ok:', "X-Ok\n", '1-Digit', '', 0] as $name) {
            try {
                $m->send('you@example.com', 'Hello', 'Body', [$name => 'v']);
                $this->fail(var_export($name, true) . ' was accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame('', (string) file_get_contents($this->log), 'a refused header sends nothing');
    }

    public function test_non_ascii_subject_and_header_values_are_sent_as_encoded_words(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Café ✓', 'Body', ['X-Note' => 'señor']);
        $out = (string) file_get_contents($this->log);
        $this->assertStringContainsString("Subject: =?UTF-8?B?" . base64_encode('Café ✓') . "?=\r\n", $out);
        $this->assertStringContainsString("X-Note: =?UTF-8?B?" . base64_encode('señor') . "?=\r\n", $out);
        $this->assertSame(1, preg_match('/^[\x00-\x7F]*$/', explode("\r\n\r\n", $out, 2)[0]), 'the header block is 7-bit');
    }

    public function test_a_long_non_ascii_subject_folds_into_short_lines_that_split_no_character(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $subject = str_repeat('Ünïcödé ', 20);
        $m->send('you@example.com', $subject, 'Body');
        $head = explode("\r\n\r\n", (string) file_get_contents($this->log), 2)[0];
        preg_match('/^Subject: (.*?)\r\n(?! )/ms', $head, $found);
        $lines = explode("\r\n", 'Subject: ' . $found[1]);
        $this->assertGreaterThan(1, count($lines));
        foreach ($lines as $i => $line) {
            $this->assertLessThanOrEqual(76, strlen($line));
            if ($i > 0) $this->assertStringStartsWith(' ', $line);
        }
        preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=/', $found[1], $words);
        foreach ($words[0] as $word) $this->assertLessThanOrEqual(75, strlen($word), 'RFC 2047 caps an encoded word at 75 characters');
        $decoded = array_map(static fn(string $w): string => (string) base64_decode($w, true), $words[1]);
        foreach ($decoded as $piece) $this->assertTrue(preg_match('//u', $piece) === 1, 'each word is whole UTF-8');
        $this->assertSame(trim($subject), implode('', $decoded));
    }

    public function test_ascii_subject_is_sent_unchanged(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Plain =?subject?=', 'Body');
        $this->assertStringContainsString("Subject: Plain =?subject?=\r\n", (string) file_get_contents($this->log));
    }

    public function test_an_address_header_encodes_only_the_display_name_so_the_address_stays_parseable(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Hi', 'Body', ['Reply-To' => 'José Núñez <jose@example.com>']);
        $out = (string) file_get_contents($this->log);
        $this->assertStringContainsString("Reply-To: =?UTF-8?B?" . base64_encode('José Núñez') . "?= <jose@example.com>\r\n", $out);
    }

    public function test_ascii_words_between_non_ascii_ones_stay_plain_and_the_value_decodes_whole(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Grüße from Köln', 'Body');
        $out = (string) file_get_contents($this->log);
        $this->assertStringContainsString("Subject: =?UTF-8?B?" . base64_encode('Grüße') . "?= from =?UTF-8?B?" . base64_encode('Köln') . "?=\r\n", $out);
    }

    public function test_a_quoted_display_name_mixing_ascii_and_non_ascii_is_encoded_whole_so_its_quotes_pair_up(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Hi', 'Body', ['Reply-To' => '"Doe, José" <jose@example.com>', 'X-Alt' => '"José Doe" <jose@example.com>']);
        $out = (string) file_get_contents($this->log);
        $this->assertStringContainsString("Reply-To: =?UTF-8?B?" . base64_encode('"Doe, José"') . "?= <jose@example.com>\r\n", $out);
        $this->assertStringContainsString("X-Alt: =?UTF-8?B?" . base64_encode('"José Doe"') . "?= <jose@example.com>\r\n", $out);
    }

    public function test_a_subject_with_an_unpaired_quote_still_goes_out_seven_bit(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $m->send('you@example.com', 'Say "Grüße aus Köln" now, "x', 'Body');
        $headers = explode("\r\n\r\n", (string) file_get_contents($this->log), 2)[0];
        $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $headers);
    }

    public function test_splitting_a_long_quoted_value_takes_linear_time(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        $start = microtime(true);
        $m->send('you@example.com', '"é" ' . str_repeat('a ', 100000), 'Body');
        $this->assertLessThan(2.0, microtime(true) - $start, 'a 200 KB subject must not take seconds to encode');
    }

    public function test_a_doubled_space_at_the_fold_never_leaves_a_line_of_only_whitespace(): void
    {
        $m = new Mailer(['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@kip.test']);
        for ($k = 70; $k <= 78; $k++) {
            $m->send('you@example.com', 'Hi', 'Body', ['X-N' => 'é ' . str_repeat('a', $k) . '  ' . str_repeat('b', 80)]);
        }
        foreach (array_filter(explode("\r\n----\r\n", (string) file_get_contents($this->log))) as $message) {
            $headers = explode("\r\n\r\n", $message, 2)[0];
            foreach (explode("\r\n", $headers) as $line) {
                $this->assertNotSame('', trim($line, ' '), 'a header line holds only whitespace');
            }
        }
    }
}
