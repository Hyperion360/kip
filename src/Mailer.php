<?php // src/Mailer.php
declare(strict_types=1);
namespace Kip;

/**
 * Plain-text or multipart (plain + HTML) transactional mail. Three transports:
 *   log. Append to a file (dev default; tests read it)
 *   mail, PHP's mail()
 *   smtp, minimal SMTP client (STARTTLS + AUTH LOGIN), zero dependencies
 * Header injection: CR/LF (and a leading "Bcc"-forming colon) cannot survive
 * line(), which flattens To, Subject and From. Extra header values go through
 * value(), which flattens CR/LF and keeps colons (list headers carry https:// URLs).
 * Extra headers are limited to names of letters, digits and dashes and cannot
 * replace From, To, Subject, Date or the MIME headers this class writes. Cc and
 * Bcc are refused too: only To gets an SMTP RCPT, so either header would show
 * an address the message is never delivered to. A non-ASCII Subject or extra
 * header value is sent as RFC 2047 encoded words; From is not encoded.
 */
final class Mailer
{
    private const RESERVED = ['from', 'to', 'cc', 'bcc', 'subject', 'date', 'mime-version'];

    /** @param array<string, mixed> $config */
    public function __construct(private array $config) {}

    /**
     * @param array<string, string> $headers extra headers, e.g. ['List-Unsubscribe' => '<https://example.test/u>']
     * @param string|null $html when set, sends multipart/alternative with this HTML part and $body as the plain part
     */
    public function send(string $to, string $subject, string $body, array $headers = [], ?string $html = null): void
    {
        $to = $this->line($to);
        $subject = $this->encoded($this->line($subject), strlen('Subject: '));
        $from = $this->line($this->config['from'] ?? 'noreply@localhost');
        $extra = '';
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            if (preg_match('/^[A-Za-z][A-Za-z0-9-]*$/D', $name) !== 1 || in_array(strtolower($name), self::RESERVED, true) || stripos($name, 'content-') === 0) {
                throw new \InvalidArgumentException('Mail header not allowed: ' . $name);
            }
            $extra .= $name . ': ' . $this->encoded($this->value((string) $value), strlen($name) + 2) . "\r\n";
        }
        match ($this->config['transport'] ?? 'log') {
            'log'  => $this->toLog($to, $subject, $body, $from, $extra, $html),
            'mail' => $this->toMail($to, $subject, $body, $from, $extra, $html),
            'smtp' => $this->toSmtp($to, $subject, $body, $from, $extra, $html),
            default => throw new \RuntimeException('Unknown mail transport: ' . $this->config['transport']),
        };
    }

    private function line(string $v): string
    {
        return str_replace(["\r", "\n", ':'], ['', ' ', ''], trim($v)); // colon strip kills header-forming payloads after CRLF removal
    }

    /** Flatten one extra header value to a single line; colons stay, because list headers carry URLs (https://...). */
    private function value(string $v): string
    {
        return str_replace(["\r", "\n"], ['', ' '], trim($v));
    }

    /**
     * A header value with any non-ASCII byte gets RFC 2047 encoded words
     * (UTF-8, base64) for each run of words holding such a byte; ASCII words
     * stay plain, so an address in <...> or a URL is still parseable. A word
     * with "<" or "@" is never encoded (an encoded word may not sit inside an
     * address). A quoted string is one word, encoded whole with its quotes so
     * they still pair up. The result folds onto continuation lines of at most 76
     * characters, $used counting the header name already on the first line.
     * Each encoded word holds whole characters only. Plain ASCII passes
     * through unchanged.
     */
    private function encoded(string $v, int $used): string
    {
        if (!self::wide($v)) return $v;
        $out = '';
        $col = $used;
        $put = static function (string $atom) use (&$out, &$col): void {
            if ($out !== '') {
                $fold = $atom !== '' && $col + 1 + strlen($atom) > 76; // never fold for an empty atom: that would leave a line of only a space
                $out .= $fold ? "\r\n " : ' ';
                $col = $fold ? 1 : $col + 1;
            }
            $out .= $atom;
            $col += strlen($atom);
        };
        $room = static fn(int $col): int => intdiv(76 - $col - strlen('=?UTF-8?B??='), 4) * 3;
        $word = static fn(string $bytes): string => '=?UTF-8?B?' . base64_encode($bytes) . '?=';
        foreach ($this->runs($v) as [$encode, $text]) {
            if (!$encode) {
                $put($text);
                continue;
            }
            $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($text); // invalid UTF-8: whole bytes
            $limit = $out === '' ? max(4, $room($col)) : $room($col + 1);
            if ($limit < 4) $limit = $room(1); // no room left on this line: the first word folds onto the next
            $chunk = '';
            foreach ($chars as $c) {
                if ($chunk !== '' && strlen($chunk . $c) > $limit) {
                    $put($word($chunk));
                    $chunk = '';
                    $limit = $room(1); // a continuation line starts with one space
                }
                $chunk .= $c;
            }
            $put($word($chunk));
        }
        return $out;
    }

    /**
     * The value's words grouped into runs of [encode?, text]: consecutive
     * words to encode share one run, since the space between two encoded
     * words is dropped on decode and must sit inside the encoded text.
     *
     * @return list<array{bool, string}>
     */
    private function runs(string $v): array
    {
        $runs = [];
        $words = [''];
        $paired = substr_count($v, '"') % 2 === 0; // unpaired quote: no quoted strings to keep whole
        $inQuote = false;
        for ($i = 0, $n = strlen($v); $i < $n; $i++) { // one pass: split on spaces outside quotes
            if ($v[$i] === ' ' && !$inQuote) {
                $words[] = '';
                continue;
            }
            if ($v[$i] === '"' && $paired) $inQuote = !$inQuote;
            $words[array_key_last($words)] .= $v[$i];
        }
        foreach ($words as $word) {
            $last = array_key_last($runs);
            $inRun = $last !== null && $runs[$last][0];
            $quoted = strlen($word) > 1 && $word[0] === '"' && $word[-1] === '"';
            $encode = (self::wide($word) && ($quoted || strpbrk($word, '<@') === false)) || ($word === '' && $inRun); // a doubled space stays inside the word
            if ($encode && $inRun) {
                $runs[$last][1] .= ' ' . $word;
            } else {
                $runs[] = [$encode, $word];
            }
        }
        return $runs;
    }

    private static function wide(string $s): bool
    {
        return preg_match('/[^\x20-\x7E]/', $s) === 1;
    }

    /**
     * Headers without To and Subject (From, MIME-Version, extra headers, Content-Type), then the body bytes.
     *
     * @return array{string, string}
     */
    private function compose(string $from, string $body, string $extra, ?string $html): array
    {
        $head = "From: {$from}\r\nMIME-Version: 1.0\r\n" . $extra;
        if ($html === null) {
            return [$head . "Content-Type: text/plain; charset=utf-8\r\n", $body];
        }
        $boundary = '=_kip_' . bin2hex(random_bytes(12));
        $part = static fn(string $type, string $text): string =>
            "--{$boundary}\r\nContent-Type: {$type}; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n");
        return [
            $head . "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n",
            "This is a multi-part message in MIME format.\r\n"
            . $part('text/plain', $body)
            . $part('text/html', $html)
            . "--{$boundary}--\r\n",
        ];
    }

    private function message(string $to, string $subject, string $from, string $body, string $extra, ?string $html): string
    {
        [$head, $part] = $this->compose($from, $body, $extra, $html);
        return "To: {$to}\r\nSubject: {$subject}\r\nDate: " . date('r') . "\r\n" . $head . "\r\n" . $part;
    }

    private function toLog(string $to, string $subject, string $body, string $from, string $extra, ?string $html): void
    {
        $path = $this->config['log_path'] ?? throw new \RuntimeException('mail.log_path is required for the log transport');
        if (file_put_contents($path, $this->message($to, $subject, $from, $body, $extra, $html) . "\r\n----\r\n", FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException("Could not write mail to {$path}");
        }
    }

    /** Needs a configured sendmail in the environment. Not unit-testable portably (the SMTP path is the tested one). */
    private function toMail(string $to, string $subject, string $body, string $from, string $extra, ?string $html): void
    {
        [$head, $part] = $this->compose($from, $body, $extra, $html);
        if (!mail($to, $subject, $part, $head)) {
            throw new \RuntimeException('mail() reported failure');
        }
    }

    private function toSmtp(string $to, string $subject, string $body, string $from, string $extra, ?string $html): void
    {
        $host = $this->config['host'] ?? throw new \RuntimeException('mail.host is required for smtp');
        $port = (int) ($this->config['port'] ?? 587);
        $sock = @fsockopen($host, $port, $errno, $errstr, 5)
            ?: throw new \RuntimeException("SMTP connect to {$host}:{$port} failed: {$errstr}");
        stream_set_timeout($sock, 5);
        try {
            $this->expect($sock, 220);
            $this->say($sock, 'EHLO kip', 250);
            if ($this->config['tls'] ?? true) {
                // Pin the TLS peer to the configured host before the upgrade, an unpinned
                // STARTTLS lets a MITM harvest the AUTH LOGIN credentials that follow.
                stream_context_set_option($sock, 'ssl', 'peer_name', $host);
                stream_context_set_option($sock, 'ssl', 'verify_peer', true);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', true);
                $this->say($sock, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('STARTTLS negotiation failed');
                }
                $this->say($sock, 'EHLO kip', 250);
            }
            if (($this->config['username'] ?? '') !== '') {
                $this->say($sock, 'AUTH LOGIN', 334);
                $this->say($sock, base64_encode($this->config['username']), 334);
                $this->say($sock, base64_encode($this->config['password'] ?? ''), 235);
            }
            $fromAddr = preg_match('/<([^>]+)>/', $from, $m) ? $m[1] : $from;
            $this->say($sock, "MAIL FROM:<{$fromAddr}>", 250);
            $this->say($sock, "RCPT TO:<{$to}>", 250);
            $this->say($sock, 'DATA', 354);
            // Dot-stuffing, RFC 5321 section 4.5.2: a line starting with a dot cannot end DATA early.
            $payload = preg_replace('/^\./m', '..', $this->message($to, $subject, $from, $body, $extra, $html)) . "\r\n.";
            $this->say($sock, $payload, 250);
            fwrite($sock, "QUIT\r\n");
        } finally {
            fclose($sock);
        }
    }

    /** @param resource $sock */
    private function say($sock, string $cmd, int $expect): void
    {
        fwrite($sock, $cmd . "\r\n");
        $this->expect($sock, $expect);
    }

    /** @param resource $sock */
    private function expect($sock, int $code): void
    {
        $deadline = time() + 30; // whole-reply budget: trickle-fed continuations must not extend it forever
        do {
            $lineIn = (string) fgets($sock, 1024);
            if (time() > $deadline) {
                throw new \RuntimeException("SMTP reply exceeded the 30s conversation deadline (expected {$code})");
            }
        } while (isset($lineIn[3]) && $lineIn[3] === '-'); // skip multi-line continuations
        if ((int) substr($lineIn, 0, 3) !== $code) {
            throw new \RuntimeException("SMTP expected {$code}, got: " . trim($lineIn));
        }
    }
}
