# 14. Email and password reset

Kip ships transactional email as a battery: `Kip\Mailer`
(`src/Mailer.php`), plain text with an optional HTML part, three transports, zero dependencies
beyond PHP itself. Its first-party consumer is the password-reset flow
the skeleton's `AuthController` ships with.

## Three transports

Mail lives under the `mail` key. `Kip\App` only constructs `Mailer`
when the key exists (the same zero-config rule as every battery). The
skeleton ships the first configuration:

```php
// log, the default transport. Appends the full message to a file.
'mail' => [
    'transport' => 'log',
    'log_path'  => __DIR__ . '/app/mail.log',
    'from'      => 'noreply@yourdomain.com',
],
```

Use `log` in development and tests. Nothing leaves the machine, and a
test can read the file back to assert on what was "sent". In
development, the admin panel shows these messages at /admin/mail
([chapter 12](12-admin-panel.md)). For production, one of:

```php
// mail, PHP's built-in mail(). The simplest path on a VPS with a
// local MTA (postfix and friends) already delivering.
'mail' => [
    'transport' => 'mail',
    'from'      => 'noreply@yourdomain.com',
],
```

```php
// smtp, a minimal SMTP client: STARTTLS + AUTH LOGIN, no dependencies.
'mail' => [
    'transport' => 'smtp',
    'host'      => 'mail.yourdomain.com',
    'port'      => 587,                       // default
    'username'  => 'noreply@yourdomain.com',  // present → AUTH LOGIN
    'password'  => getenv('KIP_SMTP_PASSWORD') ?: '',
    'tls'       => true,                      // STARTTLS, default
    'from'      => 'noreply@yourdomain.com',
],
```

Omit `transport` and you get `log`. `from` defaults to
`noreply@localhost`, set a real address or your mail lands in spam
filters.

One adjacent key matters as much as the transport: `base_url`. The
reset link must be an absolute URL, and `AuthController::remind()`
builds it as `base_url . "/auth/reset/{$token}"`. The skeleton reads
the key from the `KIP_BASE_URL` environment variable (falling back to
`http://localhost:8080`), set it in production or every reset email
points users at localhost.

## The password-reset flow, as shipped

| URL | Verb | Role |
|---|---|---|
| `/auth/forgot` | GET | the email form (`forgot()`) |
| `/auth/remind` | POST | creates the token, sends the mail (`remind()`) |
| `/auth/reset/<token>` | GET | the new-password form (`reset()`) |
| `/auth/confirm` | POST | sets the password (`confirm()`) |

Token properties, all in `src/Auth.php`:

- **32 random bytes**, hex-encoded to 64 characters
  (`bin2hex(random_bytes(32))` in `Auth::createReset()`).
- **Stored only as a sha256 hash.** A database leak yields no usable
  tokens; the raw token exists in the email and nowhere persistent.
- **Single-use**. `Auth::resetPassword()` deletes the row while
  consuming it; a replayed link fails.
- **30-minute expiry** (`time() + 1800`).
- **One live token per account**. `createReset()` deletes any
  previous token first, so the newest requested link is the only valid
  one.
- **Own throttle bucket**. Every request, hit or miss, records an
  attempt, but resets count separately from logins once the
  `login_attempts.kind` column exists (skeleton migration 006): 3 per
  account and 10 per IP per 15 minutes. Reset spam can't lock login,
  and a login flood can't block recovery ([chapter 6](06-security.md)).
- **Revokes prior sessions**. A successful reset rewrites the password
  hash, and every session logged in before it fails the epoch check
  ([chapter 6](06-security.md)).
- **No account enumeration**, an unknown email returns null and
  `remind()` renders the same "check your email" page either way; a
  mailer failure is logged server-side rather than surfacing as a
  different response.

`AuthController::confirm()` answers 422 with a friendly message for
the two failure shapes a user can hit: a password under 8 characters,
and an invalid or expired token ("request a new one").

Header injection is handled inside `Mailer`, not left to you:
`Mailer::line()` strips CR/LF. And the colon that would form a
`Bcc:` payload: from the recipient, subject, and sender before any
header line is built. A crafted address can smuggle inert words into a
header value, never a new header.

## HTML mail and extra headers

`send()` takes two optional arguments after the body: an array of extra
headers and an HTML version of the message.

```php
$mailer->send(
    'reader@example.com',
    'Your weekly digest',
    "Read it at https://example.com/digest/42",
    ['List-Unsubscribe' => '<https://example.com/unsubscribe/abc>'],
    '<p>Read it <a href="https://example.com/digest/42">here</a>.</p>',
);
```

With an HTML part, the message goes out as `multipart/alternative`: the
plain body first, then the HTML, each base64-encoded, so a client that
cannot show HTML still has the text. Write both; the plain body is the
one every reader can open.

Extra header names must be letters, digits, and dashes. `From`, `To`,
`Cc`, `Bcc`, `Subject`, `Date`, `MIME-Version`, and any `Content-*`
name throw an `InvalidArgumentException`: the first group Kip writes
itself, `Cc` and `Bcc` would name addresses the message never goes to
(only `To` gets an SMTP recipient), and a `Content-*` header would
contradict the body Kip builds. Values are flattened to one line like
every other header; colons stay, because list headers carry URLs.

In a subject or extra header value, each run of words with a non-ASCII
character goes out as RFC 2047 encoded words (`=?UTF-8?B?...?=`), folded
onto continuation lines, so mail servers that accept only 7-bit headers
still deliver it. ASCII words stay plain, and a word with `<` or `@` is
never encoded, so `Reply-To: José <jose@example.com>` keeps a parseable
address. A quoted display name with a non-ASCII character is encoded
whole, quotes included, so `"Doe, José" <jose@example.com>` stays one
name. An ASCII value is sent exactly as written. The log transport records
the encoded form, so a test that reads the log for a non-ASCII subject
should look for the encoded words; the admin mail preview decodes them.
The `To` and `From` addresses are not encoded: keep a display name in them ASCII.

## Guests, CSRF, and the token in the URL

`remind` and `confirm` are guest POSTs (no `#[Auth]`), so they pass
CSRF through the origin lane. The kernel checks `Sec-Fetch-Site` or
`Origin`/`Referer` against the request's own Host, the same protection
the blog's guest comment form gets ([chapter 6](06-security.md)). A
cross-site submission is rejected; a real user's browser passes with
no token field in the form at all.

`/auth/reset/<token>` is a plain GET: nothing to forge, and the token
itself is the bearer secret. Its 64 hex characters fit the router's
lowercase `[a-z0-9_-]` path whitelist ([chapter 2](02-routing.md)),
and `App::handle()` redacts it before audit logging: a path matching
`/auth/reset/` plus exactly 64 hex digits is persisted as
`/auth/reset/<redacted>`. Tokens never reach the log.

## Durable mail via a background job

`App::defer()` moves the send past the response, but the send still
lives inside the request's process: under `php -S` or Apache's module the
connection stays open until it finishes, and under PHP-FPM the worker is
held that long. A durable job moves it out of the process entirely. The
response queues one row; a worker you run from cron or systemd sends the
mail later ([chapter 8](08-cli.md) documents `queue:work`).

The pattern, for mail that carries no secrets. The job class (yours to
place wherever your app autoloads `App\Jobs\` from):

```php
namespace App\Jobs;

final class SendMail
{
    public function handle(array $payload): void
    {
        // The runner builds the job with no arguments, so it loads its own
        // dependencies: config, mailer, database. Nothing is injected.
        $config = require dirname(__DIR__, 2) . '/config.php';
        (new \Kip\Mailer($config['mail']))->send(
            $payload['to'],
            $payload['subject'],
            $payload['body'],
        );
    }
}
```

```php
// in the controller, wherever the mail is decided
$this->jobs->enqueue(\App\Jobs\SendMail::class, [
    'to'      => $email,
    'subject' => 'Welcome aboard',
    'body'    => "Thanks for signing up, {$name}.\n",
]);
```

`$this->jobs` is a `Kip\Jobs` (constructor-injected; the container
autowires it over the bound `Kip\Database`). The INSERT joins whatever
transaction the controller has open, so a request that rolls back takes
its queued mail with it. The trade is operational, and it is real: no
worker running means no mail leaves. `queue:work --once` from a
once-per-minute cron is the smallest honest deployment.

Two optional arguments delay a job or retry it when it throws:

```php
$this->jobs->enqueue(\App\Jobs\SendDigest::class, ['user_id' => $id], delaySeconds: 3600);
$this->jobs->enqueue(\App\Jobs\SyncFeed::class, ['feed' => $url], maxAttempts: 3);
```

A retried job waits 30 seconds after its first failure, doubling each
time up to an hour, and keeps its payload until it succeeds or runs out of
attempts. `queue:work` prints `failed, attempt N of M, retrying at ...` on
STDERR for each rescheduled attempt and exits 1 in `--once` mode
([chapter 8](08-cli.md)). Retry only a job that is safe to run twice: a mail
job that fails after the SMTP server accepted the message sends it again.
Retries cover a job that throws. A worker killed mid-job (out of memory, a
`kill -9`, a deploy) leaves its row `running`, and nothing retries it on its
own. `$jobs->recoverStale(900)` finds rows claimed more than 900 seconds
ago: one with attempts left goes back to `pending`, due now, and every other
one becomes `failed`, so a job queued without retries never runs twice. It
returns the counts, as `['requeued' => 1, 'failed' => 0]`. Run it from a
schedule with a threshold well above your longest job: a worker still busy
past it loses the row, and its late result is refused with an exception
rather than recorded. That exception ends a `queue:work` process, so run the
worker under a supervisor (systemd, or cron with `--once`) that starts it
again. `markDone()` and `markFailed()` likewise write only a row
that is still `running`.
Both arguments need three columns on `jobs`, which new apps have from their
first migration. An app created earlier adds them with its own migration
(`php bin/kip make:migration add_jobs_run_at_and_attempts`), then runs
`php bin/kip migrate`:

```php
public function up(Kip\Database $db): void
{
    $db->query('ALTER TABLE jobs ADD COLUMN run_at TEXT'); // MySQL: VARCHAR(20), see below
    $db->query('ALTER TABLE jobs ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0');
    $db->query('ALTER TABLE jobs ADD COLUMN max_attempts INTEGER NOT NULL DEFAULT 1');
    $db->query('CREATE INDEX idx_jobs_status_run_at_id ON jobs (status, run_at, id)');
    $db->query('DROP INDEX idx_jobs_status_id'); // MySQL: DROP INDEX idx_jobs_status_id ON jobs
}
```

The new index keeps a claim at two index seeks however many delayed jobs
are waiting; the old `(status, id)` index is no longer used once the
columns exist. Due jobs run in id order among immediate jobs, and in
due-time order among delayed ones.

Keep `run_at` as text: it holds a fixed-width UTC string and is compared
as text, so a `DATETIME` or `TIMESTAMP` column would break the comparison.
On MySQL, declare it `VARCHAR(20)` instead of `TEXT`, because MySQL refuses
to index a `TEXT` column without a prefix length; `status` needs a
`VARCHAR` type there for the same reason.

Without the migration, plain `enqueue()` works exactly as before, and a delay
or retry request throws an error that names the migration. On PostgreSQL with
the older schema, the failing column probe leaves an open transaction
aborted, so the first `enqueue()` with a delay or retries inside one fails;
run the migration first.

`bin/kip` is copied into each app, so an app created earlier keeps its old
worker, which prints `done` and exits 0 when a job is rescheduled. Before
that app uses `maxAttempts`, copy the `queue:work` handling from the current
`skeleton/bin/kip`, or the whole file. Then restart any running `queue:work`
workers after migrating: a worker caches the schema probe for its whole life
and keeps treating the table as the older one until it restarts.

Two rules keep the pattern safe:

- **A payload is plaintext database content.** It sits in the `jobs`
  table as JSON, it survives in backups, and a failed row keeps it for
  diagnosis. Never put a bearer secret in one, and that includes the
  raw password-reset token, which the rest of this chapter works hard
  to keep out of persistent storage.
- **A job that writes content tables bypasses the page cache's
  invalidation** (that wiring belongs to the request path in
  `App::runDeferred()`). A job that edits rows behind cached pages
  should purge them itself after committing:
  `(new \Kip\Cache\PageCache($cacheDb, 3600))->purgeByTables(['posts'])`.

The reset email specifically: the token is the problem, so the job
creates it. The payload carries only the email and the requesting IP;
`handle()` calls `Auth::createReset()` (which rotates the account's one
live token and enforces the reset throttle, so unknown accounts cost the
worker a no-op, exactly as they cost the request one today) and sends
the link for the token it just created. The raw token exists in the
email and nowhere persistent, same as the shipped flow:

```php
final class SendResetMail
{
    public function handle(array $payload): void
    {
        $config = require dirname(__DIR__, 2) . '/config.php';
        $db = new \Kip\Database($config['db']['dsn']);
        $store = [];
        $token = (new \Kip\Auth($db, new \Kip\Session($store)))
            ->createReset($payload['email'], $payload['ip']);
        if ($token === null) return; // unknown account: same silence as the request path
        $url = rtrim($config['base_url'], '/') . "/auth/reset/{$token}";
        (new \Kip\Mailer($config['mail']))->send(
            $payload['email'],
            'Reset your password',
            "Someone (hopefully you) asked to reset the password for this address.\n\n"
            . "Reset link (valid 30 minutes):\n{$url}\n\nIf this wasn't you, ignore this email.",
        );
    }
}
```

Swapping the skeleton's `remind()` to this shape means the request
records its own throttle attempt (as shipped) and queues
`SendResetMail` with `['email' => ..., 'ip' => $request->ip]`; the
worker's `createReset()` then counts a second attempt in the same
buckets. That is the cost of moving generation to send time; with the
shipped 3-per-account and 10-per-IP limits over 15 minutes it leaves
each real request one reset, which is the intent of the throttle
anyway. The skeleton keeps `App::defer()` as shipped, because it needs
no cron to work; the job is the shape you graduate to when the timing
gap under `php -S` or Apache module mode matters, or when you want the
failure to be a visible row instead of a log line.

## What isn't here

- **No attachments, one recipient.** A message is plain text, or plain
  text plus one HTML part. There are no attachments, inline images, or
  `Cc`/`Bcc` recipients.
- **No automatic retry, and the queue is opt-in.** `send()` is synchronous
  and never retries itself. It is bounded by the 5-second connect/read
  timeouts and a 30-second whole-conversation deadline. The skeleton's
  `remind()` wraps it in `App::defer()`, which runs it after the response is sent: the reset email goes only to
  existing accounts, so sending it inside the request made a known email
  answer slower than an unknown one (measured: 5.0s against 0.02s with a
  stalled relay). Under PHP-FPM, `fastcgi_finish_request()` closes the
  connection before deferred work runs, so the client sees no
  difference; the worker is still held until the send finishes.
  `runDeferred()` closes the session before it runs the queue: PHP's file
  sessions stay locked until the script ends, and a send that holds the
  lock would stall the visitor's next request only when the account
  exists. Other
  servers (`php -S`, Apache's module) keep the connection open until the
  script ends, so the gap returns there. Do the same with any mail you
  send only in some cases. The durable answer is the background job
  above; a queued mail job can opt into retries with `maxAttempts`, and
  a job that runs out of attempts leaves a failed row you can read.
- **No email verification.** Kip has no public registration route to
  trigger one (`Auth::register()` exists as a method; the skeleton
  ships no signup form). That's a design fact, not unfinished work.
  see [design decisions](../design-decisions.md).

## How it works

`Mailer::send()` sanitizes its three header values through `line()`,
checks each extra header name and flattens its value, then routes on a single `match` over the transport. `log` appends the
headers and body to `log_path`; `mail` wraps PHP's `mail()`; anything
else throws. `smtp` is a hand-rolled client: `fsockopen` the host,
then `say()`/`expect()` pairs. `expect()` reads each reply line,
skips multi-line continuations (a `-` in the fourth column), and
throws a `RuntimeException` naming the expected and actual codes when
they disagree. The sequence is EHLO, STARTTLS
(`stream_socket_enable_crypto`) plus a second EHLO, AUTH LOGIN with
base64 credentials when a username is configured, then MAIL FROM /
RCPT TO / DATA. Inside DATA the body is dot-stuffed.
`preg_replace('/^\./m', '..', $body)`, per RFC 5321 §4.5.2, so a
body line starting with a dot can't terminate the message early.

The tests pin each property: `tests/MailerTest.php` reads back the
log transport's file, including a header-injection attempt that must
arrive as inert words; `tests/AuthResetTest.php` covers the round
trip, the sha256 storage, single-use, expiry, predecessor
invalidation, and the shared throttle.
