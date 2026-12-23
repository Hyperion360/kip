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
     * A header value with any non-ASCII byte becomes RFC 2047 encoded words
     * (UTF-8, base64), folded onto continuation lines. Each word holds whole
     * characters only, sized so its line stays within 78 characters after
     * the $used characters already on it (the header name). Plain ASCII
     * passes through unchanged.
     */
    private function encoded(string $v, int $used): string
    {
        if (preg_match('/[^\x20-\x7E]/', $v) !== 1) return $v;
        $chars = preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($v); // invalid UTF-8: whole bytes
        $room = static fn(int $used): int => max(4, intdiv(76 - $used - strlen('=?UTF-8?B??='), 4) * 3);
        $words = [];
        $chunk = '';
        $limit = $room($used);
        foreach ($chars as $c) {
            if ($chunk !== '' && strlen($chunk . $c) > $limit) {
                $words[] = $chunk;
                $chunk = '';
                $limit = $room(1); // a continuation line starts with one space
            }
            $chunk .= $c;
        }
        $words[] = $chunk;
        return implode("\r\n ", array_map(static fn(string $w): string => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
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
