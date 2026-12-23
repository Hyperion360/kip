<?php // src/Admin/Controllers/AdminController.php

declare(strict_types=1);
namespace Kip\Admin\Controllers;

use Kip\Admin\Flag;
use Kip\Admin\ReadOnlyConnection;
use Kip\Admin\Schema;
use Kip\App;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Redirects;
use Kip\RequestLog;
use Kip\Routing\Auth;
use Kip\Routing\Post;
use Kip\Session;
use Kip\Theme;
use Kip\View;

final class AdminController
{
    private const PER_PAGE = 50;
    /** The mail preview reads at most this much from the end of the log file. */
    private const MAIL_TAIL_BYTES = 1048576;
    private const MAIL_SHOWN = 50;
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];
    private View $view;
    private Schema $schema;
    private string $adminEmail = '';

    public function __construct(private Database $db, private Session $session, private Request $request, private App $app)
    {
        // Framework-shipped views, deliberately NOT the app's container View,
        // whose root is the app's own views directory.
        $this->view = new View(dirname(__DIR__) . '/views');
        $this->schema = new Schema($db);
    }

    /**
     * Fail-closed, DEFAULT-DENY admin gate (eng-review D4: the single home for
     * all guard logic. Actions never inline these checks). #[Auth] guarantees
     * a logged-in session; this adds: is_admin must be EXPLICITLY 1
     * (Flag::on(): never cast first), a missing users table, missing column,
     * missing row, 0, or a value such as '1x' or 1.9 all deny. When a table
     * name is given it must also pass the Schema whitelist.
     */
    private function deny(?string $table = null): ?Response
    {
        try {
            $row = $this->db->one('SELECT is_admin, email FROM users WHERE id = ?', [$this->session->get('user_id')]);
        } catch (\PDOException) {
            // An email-less users table (or a genuinely missing table/column) falls
            // back to the minimal gate query; only its failure denies. The broad
            // catch is inherited from the original gate: a real database failure
            // denies with the same message, it never passes.
            try {
                $row = $this->db->one('SELECT is_admin FROM users WHERE id = ?', [$this->session->get('user_id')]);
            } catch (\PDOException) {
                return new Response('Admin requires a users table with an is_admin column: see the admin guide chapter.', 403);
            }
        }
        if (!Flag::on($row['is_admin'] ?? null)) return new Response('Forbidden', 403);
        $this->adminEmail = (string) ($row['email'] ?? '');
        if ($table !== null && !$this->schema->has($table)) return new Response('Unknown table', 404);
        return null;
    }

    /**
     * Render an admin view with the frame every page shares: sidebar tables,
     * signed-in identity, theme, CSRF token, return path. Actions pass only
     * what is theirs. activeTable comes from the action's own 'table' key so
     * the sidebar can mark the current table; inspect marks SQL browser / log.
     *
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data = []): string
    {
        $tables = [];
        foreach ($this->schema->tables() as $t) {
            $tables[$t] = $this->schema->count($t);
        }
        $back = $this->request->path;
        if ($this->request->get !== []) $back .= '?' . http_build_query($this->request->get);
        return $this->view->render($template, $data + [
            'tables' => $tables,
            'email' => $this->adminEmail,
            'theme' => $this->currentTheme(),
            'csrf' => $this->session->csrfToken(),
            'back' => $back,
            'activeTable' => $data['table'] ?? null,
            'inspect' => $data['inspect'] ?? '',
            'perPage' => self::PER_PAGE,
            'mailPreview' => $this->mailLogPath() !== null,
        ]);
    }

    /** '' = follow the OS (prefers-color-scheme); anything else is a forced theme.
     *  The panel's own kip_theme cookie wins; without it, a host site's `theme`
     *  cookie (night/dark, paper/sepia/light) is honored so the two surfaces agree. */
    private function currentTheme(): string
    {
        return Theme::current($this->request, 'kip_theme', ['light', 'dark']) ?? Theme::siteScheme($this->request) ?? '';
    }

    /**
     * Zero-JS appearance switch: the sidebar's three submit buttons land here,
     * the answer is a cookie plus a redirect back to the page that posted.
     * back is a path whitelist, not an open redirect: it must start with /admin,
     * and CR/LF/backslash fall back (Response rejects header injection anyway).
     */
    #[Auth] #[Post]
    public function theme(): Response
    {
        if ($r = $this->deny()) return $r;
        $value = $this->request->postStr('theme');
        if (!in_array($value, ['auto', 'light', 'dark'], true)) $value = 'auto';
        $back = $this->request->postStr('back');
        // /admin exactly (with or without a query string), or /admin/... : the
        // alternation must bless "?", or a back value like /admin?status=2 loses
        // its query to the fallback. A strict prefix would bless /administrator,
        // and dot segments would let /admin/../x normalize outside the panel's
        // URL space, so both are rejected. The prefix rule is the panel's own;
        // the generic half (leading slash, CR/LF, backslash, dot segments) is
        // Redirects::safeReturn's, shared with the blog's theme endpoint.
        if (preg_match('#^/admin(/|\?|$)#', $back) !== 1) {
            $back = '/admin';
        } else {
            $back = Redirects::safeReturn($back, '/admin');
        }
        // Path=/ on both public and admin surfaces (Round 4): the theme applies
        // to every page of an app, so one cookie carries one preference. A
        // cookie-bearing request is personal for the page cache (App marks it
        // BYPASS), which is correct: a visitor who picked light/dark renders
        // different HTML; auto deletes the cookie and restores caching.
        $cookie = $value === 'auto'
            ? Theme::clearCookie('kip_theme', $this->request->secure)
            : Theme::cookie('kip_theme', $value, secure: $this->request->secure);
        return new Response('', 302, ['Location' => $back, 'Set-Cookie' => $cookie]);
    }

    /**
     * Fetch one row by SQLite rowid (eng-review D2: admin URLs route by rowid,
     * never by PK value. An email or other non-slug PK would fail the router's
     * [a-z0-9_-] whitelist). WITHOUT ROWID tables are unsupported (documented).
     * @return array<array-key, mixed>|null
     */
    private function row(string $table, string $rid): ?array
    {
        return $this->db->one("SELECT rowid AS __rid, * FROM \"{$table}\" WHERE rowid = ?", [$rid]);
    }

    #[Auth]
    public function index(): Response|string
    {
        if ($r = $this->deny()) return $r;
        return $this->render('index', ['title' => 'Tables']);
    }

    #[Auth]
    public function browse(string $table): Response|string
    {
        if ($r = $this->deny($table)) return $r;
        $page = max(1, (int) $this->request->str('page'));
        $rows = $this->db->all(
            "SELECT rowid AS __rid, * FROM \"{$table}\" ORDER BY rowid DESC LIMIT ? OFFSET ?",   // n+1 probe, PostsController convention
            [self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE]
        );
        $hasNext = count($rows) > self::PER_PAGE;
        return $this->render('browse', [
            'table' => $table,
            'columns' => $this->schema->columns($table),
            'rows' => array_slice($rows, 0, self::PER_PAGE),
            'page' => $page,
            'hasNext' => $hasNext,
            'total' => $this->schema->count($table),
            'title' => "Browse {$table}",
        ]);
    }

    /**
     * SQL browser section (read-only by database enforcement, not by parsing):
     * every content read below goes through a SECOND PDO handle SQLite opens
     * read-only (ReadOnlyConnection). deny()/Schema stay the gate, exactly as
     * for the CRUD routes above; only the reading surface differs.
     */

    /** The browser's read-only connection, or null when the app DB is not a file-backed SQLite database. */
    private function browser(): ?ReadOnlyConnection
    {
        return ReadOnlyConnection::fromDsn($this->db->dsn());
    }

    private static function needsFileBackedDb(): Response
    {
        return new Response('The SQL browser needs a file-backed SQLite database (config db.dsn).', 501);
    }

    #[Auth]
    public function sql(): Response|string
    {
        if ($r = $this->deny()) return $r;
        if ($this->browser() === null) return self::needsFileBackedDb();
        // The frame's Schema list is the same membership the browser would list
        // (ledger excluded on both sides), so the home page reuses it instead of
        // counting every table twice.
        return $this->render('sql', ['title' => 'SQL browser', 'inspect' => 'sql']);
    }

    #[Auth]
    public function schema(string $table): Response|string
    {
        if ($r = $this->deny($table)) return $r;
        $ro = $this->browser();
        if ($ro === null) return self::needsFileBackedDb();
        return $this->render('schema', [
            'table' => $table,
            'columns' => $ro->columns($table),
            'create' => $ro->createSql($table),
            'count' => $ro->count($table),
            'title' => "Schema {$table}",
            'inspect' => 'sql',
        ]);
    }

    #[Auth]
    public function data(string $table): Response|string
    {
        if ($r = $this->deny($table)) return $r;
        $ro = $this->browser();
        if ($ro === null) return self::needsFileBackedDb();
        $page = min(max(1, (int) $this->request->str('page')), 1000000); // clamp: (PHP_INT_MAX-1)*50 would bind a float
        $col = $this->request->str('col');
        $op = $this->request->str('op');
        $val = $this->request->str('val');
        try {
            $rows = $ro->rows($table, $col === '' ? null : $col, $op, $val, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        } catch (\InvalidArgumentException $e) {
            return new Response($e->getMessage(), 422);
        }
        $hasNext = count($rows) > self::PER_PAGE;
        // password_hash never appears as a filter option (a hash filter would
        // turn row visibility into a hash-extraction oracle).
        $filterColumns = array_values(array_filter(
            $ro->columns($table),
            static fn(array $c): bool => $c['name'] !== 'password_hash'
        ));
        return $this->render('data', [
            'table' => $table,
            'columns' => $ro->columns($table),
            'rows' => array_slice($rows, 0, self::PER_PAGE),
            'page' => $page,
            'hasNext' => $hasNext,
            'col' => $col,
            'op' => $op,
            'val' => $val,
            'filterColumns' => $filterColumns,
            'operators' => ReadOnlyConnection::OPERATORS,
            'title' => "Data {$table}",
            'inspect' => 'sql',
        ]);
    }

    /** Zero-JS two-step delete: the browse link lands here, the confirm form re-POSTs to delete(). */
    #[Auth]
    public function confirmdelete(string $table, string $rid): Response|string
    {
        if ($r = $this->deny($table)) return $r;
        $row = $this->row($table, $rid);
        if ($row === null) return new Response('Row not found', 404);
        return $this->render('confirm', [
            'table' => $table, 'rid' => $rid,
            'preview' => $this->rowPreview($table, $row),
            'title' => "Delete {$table} row {$rid}?",
        ]);
    }

    #[Auth]
    public function create(string $table): Response|string
    {
        if ($r = $this->deny($table)) return $r;
        return $this->formPage($table, null, []);
    }

    #[Auth] #[Post]
    public function store(string $table): Response
    {
        if ($r = $this->deny($table)) return $r;
        [$data, $error, $field] = $this->formData($table, creating: true);
        if ($error !== null) return $this->invalid($table, null, $error, $field);
        if ($data === []) { // every field was blank and left to its default; INSERT () VALUES () is invalid SQL
            if ($this->editable($table, creating: true) === []) return $this->invalid($table, null, "Table {$table} has no admin-editable columns");
            return $this->write("INSERT INTO \"{$table}\" DEFAULT VALUES", [], $table, null);
        }
        $cols = array_keys($data);
        $quoted = implode(', ', array_map(static fn(string $c): string => "\"{$c}\"", $cols));
        $marks  = implode(', ', array_fill(0, count($cols), '?'));
        return $this->write("INSERT INTO \"{$table}\" ({$quoted}) VALUES ({$marks})", array_values($data), $table, null);
    }

    #[Auth]
    public function edit(string $table, string $rid): Response|string
    {
        if ($r = $this->deny($table)) return $r;
        $record = $this->row($table, $rid);
        if ($record === null) return new Response('Row not found', 404);
        return $this->formPage($table, $rid, $record);
    }

    #[Auth] #[Post]
    public function update(string $table, string $rid): Response
    {
        if ($r = $this->deny($table)) return $r;
        if ($this->row($table, $rid) === null) return new Response('Row not found', 404);
        [$data, $error, $field] = $this->formData($table, creating: false);
        if ($error !== null) return $this->invalid($table, $rid, $error, $field);
        if ($data === []) return Response::redirect("/admin/browse/{$table}");
        $sets = implode(', ', array_map(static fn(string $c): string => "\"{$c}\" = ?", array_keys($data)));
        return $this->write("UPDATE \"{$table}\" SET {$sets} WHERE rowid = ?", [...array_values($data), $rid], $table, $rid);
    }

    /**
     * Run a store or update write. A constraint the form cannot check (a
     * duplicate UNIQUE value, a foreign key with no parent, a CHECK), or a
     * non-integer sent to an INTEGER PRIMARY KEY (SQLite error 20, datatype
     * mismatch), re-shows the form with SQLite's own message; any other
     * database error propagates. $rid is null for a store.
     *
     * @param list<mixed> $params
     */
    private function write(string $sql, array $params, string $table, ?string $rid): Response
    {
        try {
            $this->db->query($sql, $params);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '23000' && ($e->errorInfo[1] ?? null) !== 20) throw $e;
            // the view escapes the message: a trigger's RAISE() may quote the submitted value
            return $this->invalid($table, $rid, 'Could not save the row: ' . (string) ($e->errorInfo[2] ?? 'a constraint failed'));
        }
        return Response::redirect("/admin/browse/{$table}");
    }

    /**
     * A failed store or update: the same form again, inside the panel, with
     * the error on top and every typed value kept (never a typed password).
     * $rid is null for a store.
     */
    private function invalid(string $table, ?string $rid, string $error, ?string $field = null): Response
    {
        $creating = $rid === null;
        $typed = [];
        foreach ($this->formColumns($table, $creating) as $c) {
            $name = (string) $c['name'];
            if ($name === 'password_hash') continue;
            $typed[$name] = str_starts_with($name, 'is_')
                ? ($this->request->postStr($name) !== '' ? 1 : 0)
                : $this->request->str($name);
        }
        $row = $creating ? [] : ($this->row($table, $rid) ?? []);
        return new Response($this->formPage($table, $rid, $typed + $row, $error, $field), 422);
    }

    /**
     * The create form ($rid null) or the edit form. The edit side note lists
     * the set-once values (keys, *_at) the form cannot change.
     *
     * @param array<array-key, mixed> $record
     */
    private function formPage(string $table, ?string $rid, array $record, ?string $error = null, ?string $field = null): string
    {
        $creating = $rid === null;
        $columns = $this->formColumns($table, $creating);
        $fixed = [];
        if (!$creating) {
            $editable = array_column($columns, 'name');
            foreach ($this->schema->columns($table) as $c) {
                $name = (string) $c['name'];
                if (in_array($name, $editable, true) || $name === 'password_hash' || strtoupper((string) $c['type']) === 'BLOB') continue;
                if (array_key_exists($name, $record)) $fixed[] = $name;
            }
        }
        return $this->render('form', [
            'table' => $table, 'record' => $record, 'columns' => $columns,
            'fixed' => $fixed, 'foreign' => $this->schema->foreignKeys($table),
            'action' => $creating ? "/admin/store/{$table}" : "/admin/update/{$table}/{$rid}",
            // the tab title is the first thing a screen reader speaks on load; role="alert" on a fresh page often is not spoken at all
            'title' => ($error === null ? '' : 'Not saved: ') . ($creating ? "New {$table} row" : "Edit {$table} row {$rid}"),
            'creating' => $creating, 'error' => $error, 'invalidField' => $field,
            // the theme toggle returns here; after a failed save the request path is the POST-only store or update route
            'back' => $creating ? "/admin/create/{$table}" : "/admin/edit/{$table}/{$rid}",
        ]);
    }

    #[Auth] #[Post]
    public function delete(string $table, string $rid): Response
    {
        if ($r = $this->deny($table)) return $r;
        $this->db->query("DELETE FROM \"{$table}\" WHERE rowid = ?", [$rid]);
        return Response::redirect("/admin/browse/{$table}");
    }

    /**
     * Read-only viewer over the audit log (ch. 9's logs.sqlite requests
     * table): one keyset-paginated SELECT per view, newest first, with
     * method / status-class / path-prefix / user filters. The row IS the
     * data, so there is no detail view. Retention owns deletion; this action
     * never writes, and a POST here is a 405 (no verb attribute).
     */
    #[Auth]
    public function logs(): Response|string
    {
        if ($r = $this->deny()) return $r;
        // Guard BEFORE any container lookup: an app without log_db has no bound
        // RequestLog, and autowiring one would build it against the CONTENT
        // database, creating a requests table there. The deny() precedent for
        // an environment gap is a 403 that names the missing piece.
        $logDb = $this->app->config('log_db');
        if (!is_array($logDb) || !isset($logDb['dsn'])) {
            return new Response('The logs viewer requires a log_db database: see the admin guide chapter.', 403);
        }
        $f = $this->logFilters();
        $rows = $this->app->container->make(RequestLog::class)->page($f, self::PER_PAGE + 1);
        $shown = array_slice($rows, 0, self::PER_PAGE);
        $beyond = count($rows) > self::PER_PAGE; // one row exists past the page, away from the cursor
        $query = [];
        if (isset($f['method'])) $query['method'] = $f['method'];
        if (isset($f['status'])) $query['status'] = (string) $f['status'];
        if (isset($f['path'])) $query['path'] = $f['path'];
        if (isset($f['user_id'])) $query['user_id'] = (string) $f['user_id'];
        if (isset($f['guests'])) $query['guests'] = '1';
        $url = static function (array $extra) use ($query): string {
            $q = http_build_query($query + $extra);
            return '/admin/logs' . ($q === '' ? '' : '?' . $q);
        };
        // Rows are newest first, so $shown[0] is the page's newest row and the
        // last element its oldest. Next always paginates older (before = the
        // oldest shown id), Prev newer (after = the newest shown id). On a
        // forward window the probe row proves an older page; on an after
        // window it proves a newer one. The other side is optimistic: a link
        // whose target retention removed lands on an empty window with a
        // Newest reset, never an error.
        $isAfter = isset($f['after']);
        $first = $shown === [] ? null : (int) $shown[count($shown) - 1]['id'];
        $last = $shown === [] ? null : (int) $shown[0]['id'];
        return $this->render('logs', [
            'rows' => $shown,
            'title' => 'Requests',
            'filters' => [
                'method' => $f['method'] ?? '',
                'status' => isset($f['status']) ? (string) $f['status'] : '',
                'path' => $f['path'] ?? '',
                'user_id' => isset($f['user_id']) ? (string) $f['user_id'] : '',
                'guests' => isset($f['guests']),
            ],
            'links' => [
                'next' => $shown !== [] && ($isAfter ? $first > 1 : $beyond) ? $url(['before' => (string) $first]) : null,
                'prev' => $shown !== [] && ($isAfter ? $beyond : isset($f['before'])) ? $url(['after' => (string) $last]) : null,
                'newest' => ($isAfter || isset($f['before']) || $shown === []) ? $url([]) : null,
            ],
            'inspect' => 'logs',
        ]);
    }

    /**
     * Dev-only preview of the log mail transport: the newest messages in
     * mail.log, links clickable. The log holds live reset tokens, so the page
     * exists only when env is 'dev', the transport is 'log', and base_url names this machine. The file path
     * comes from config alone; nothing in the request can choose it.
     */
    #[Auth]
    public function mail(): Response|string
    {
        if ($r = $this->deny()) return $r;
        $path = $this->mailLogPath();
        if ($path === null) {
            return new Response("The mail preview needs env 'dev', mail.transport 'log' with a log_path, and a base_url on localhost, *.localhost, *.test, or a loopback address: see the admin guide chapter.", 404);
        }
        [$messages, $older] = self::readMailLog($path);
        return $this->render('mail', ['inspect' => 'mail', 'messages' => $messages, 'older' => $older, 'logPath' => $path, 'windowMiB' => intdiv(self::MAIL_TAIL_BYTES, 1048576)]);
    }

    /** The configured log path when the preview is allowed, else null. Config only: no query, no request input. */
    private function mailLogPath(): ?string
    {
        $mail = $this->app->config('mail');
        if ($this->app->config('env') !== 'dev' || !is_array($mail) || ($mail['transport'] ?? 'log') !== 'log') {
            return null;
        }
        if (!self::isLocalBaseUrl((string) $this->app->config('base_url', 'http://localhost:8080'))) {
            return null; // a server left on dev in production still has its real domain here
        }
        $path = $mail['log_path'] ?? null;
        return is_string($path) && $path !== '' ? $path : null;
    }

    /** Whether base_url names this machine: localhost, *.localhost, *.test, or a loopback address. */
    private static function isLocalBaseUrl(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') return false;
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.test')) return true;
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) return $host === '::1';
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.');
    }

    /**
     * Parse the tail of a log-transport file into messages, newest first.
     * Mailer::toLog() writes headers, a blank line, the body, then a line of
     * four dashes; an HTML message's body is a multipart one (see plainText()). Reading starts at most MAIL_TAIL_BYTES from the end; a
     * message cut by that start is dropped rather than shown half. The second
     * element says whether older material exists: the tail was truncated, or
     * more than MAIL_SHOWN complete messages were in it.
     *
     * @return array{0: list<array{to: string, subject: string, date: string, parts: list<array{0: string, 1: bool}>}>, 1: bool}
     */
    private static function readMailLog(string $path): array
    {
        $size = is_file($path) ? (int) filesize($path) : 0;
        if ($size === 0) return [[], false];
        $fh = fopen($path, 'rb');
        if ($fh === false) return [[], false];
        $start = max(0, $size - self::MAIL_TAIL_BYTES);
        fseek($fh, $start);
        $raw = (string) stream_get_contents($fh);
        fclose($fh);
        $chunks = explode("\r\n----\r\n", $raw);
        array_pop($chunks); // text after the last separator: empty, or a write in progress
        if ($start > 0) array_shift($chunks); // the first chunk is possibly cut by the tail start: drop it rather than show half
        $older = $start > 0 || count($chunks) > self::MAIL_SHOWN;
        $messages = [];
        foreach (array_reverse(array_slice($chunks, -self::MAIL_SHOWN)) as $chunk) {
            $chunk = self::scrubUtf8($chunk);
            [$head, $body] = array_pad(explode("\r\n\r\n", $chunk, 2), 2, '');
            $headers = [];
            $name = '';
            foreach (explode("\r\n", $head) as $line) {
                if ($name !== '' && ($line[0] ?? '') === ' ') { // a folded continuation line
                    $headers[$name] .= $line;
                    continue;
                }
                [$name, $value] = array_pad(explode(': ', $line, 2), 2, '');
                $name = strtolower($name);
                $headers[$name] = $value;
            }
            $headers = array_map(self::decodeWords(...), $headers);
            $messages[] = [
                'to' => $headers['to'] ?? '',
                'subject' => $headers['subject'] ?? '',
                'date' => $headers['date'] ?? '',
                'parts' => self::linkParts(self::plainText($headers['content-type'] ?? '', $body)),
            ];
        }
        return [$messages, $older];
    }

    /** Decode Mailer's RFC 2047 UTF-8 base64 words; the space folded between two words is not text. */
    private static function decodeWords(string $value): string
    {
        $pattern = '/=\?UTF-8\?B\?([A-Za-z0-9+\/=]*)\?=/i';
        $value = (string) preg_replace('/(\?=)\s+(?==\?UTF-8\?B\?)/i', '$1', $value);
        return self::scrubUtf8((string) preg_replace_callback($pattern, static fn(array $m): string => (string) base64_decode($m[1], true), $value));
    }

    /**
     * The readable text of a logged body. A multipart/alternative message
     * (Mailer's HTML mail) shows its base64 text/plain part, decoded; the HTML
     * part is never shown, so the page renders no markup from the log.
     */
    private static function plainText(string $contentType, string $body): string
    {
        if (preg_match('~^multipart/alternative;\s*boundary="([^"]+)"~i', $contentType, $m) !== 1) {
            return $body;
        }
        foreach (explode('--' . $m[1], $body) as $part) {
            [$head, $text] = array_pad(explode("\r\n\r\n", ltrim($part, "\r\n"), 2), 2, '');
            if (stripos($head, 'Content-Type: text/plain') === false) continue;
            $decoded = stripos($head, 'Content-Transfer-Encoding: base64') === false ? $text : base64_decode(preg_replace('/\s+/', '', $text) ?? '', true);
            return self::scrubUtf8($decoded === false ? $text : $decoded);
        }
        return $body;
    }

    /**
     * Replace invalid UTF-8 bytes with U+FFFD, so the view's escaping (which
     * returns '' for invalid input) still shows the valid text. Plain PCRE:
     * the framework requires no mbstring.
     */
    private static function scrubUtf8(string $text): string
    {
        return (string) preg_replace(
            '/(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})(*SKIP)(*FAIL)|./s',
            "\u{FFFD}",
            $text
        );
    }

    /**
     * Split text into [segment, isLink] pairs; only http(s) URLs are links.
     * The view escapes every segment and every href, so a link can never
     * carry markup or a script scheme.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private static function linkParts(string $text): array
    {
        $parts = [];
        $at = 0;
        // The last character may not be sentence punctuation, so "(see https://x/y)." links https://x/y.
        if (preg_match_all('~https?://[^\s<>"\']*[^\s<>"\'.,;:!?)\]]~', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$url, $offset]) {
                if ($offset > $at) $parts[] = [substr($text, $at, $offset - $at), false];
                $parts[] = [$url, true];
                $at = $offset + strlen($url);
            }
        }
        if ($at < strlen($text)) $parts[] = [substr($text, $at), false];
        return $parts;
    }

    /**
     * Validate raw query input into RequestLog::page()'s shape. Nothing is
     * coerced: a value that is not a decimal-string scalar (arrays, floats,
     * garbage, overflow) is dropped, and cursors must be positive. `before`
     * wins over `after`; both together would be a contradictory window.
     *
     * @return array{method?:string,status?:int,path?:string,user_id?:int,guests?:bool,before?:int,after?:int}
     */
    private function logFilters(): array
    {
        $uint = static function (mixed $v): ?int {
            if (!is_string($v) || preg_match('/^\d+$/', $v) !== 1) return null;
            $int = filter_var($v, FILTER_VALIDATE_INT);
            return $int === false ? null : $int;
        };
        $f = [];
        $m = $this->request->input('method');
        if (is_string($m)) {
            $m = strtoupper(trim($m));
            if (in_array($m, self::METHODS, true)) $f['method'] = $m;
        }
        $s = $uint($this->request->input('status'));
        if ($s !== null && $s >= 2 && $s <= 5) $f['status'] = $s;
        $p = $this->request->input('path');
        if (is_string($p) && trim($p) !== '') $f['path'] = trim($p);
        $u = $uint($this->request->input('user_id'));
        if ($u !== null) $f['user_id'] = $u;
        if ($uint($this->request->input('guests')) === 1) $f['guests'] = true; // 0 is a real user id, not a guest sentinel
        $before = $uint($this->request->input('before'));
        if ($before !== null && $before > 0) {
            $f['before'] = $before;
        } else {
            $after = $uint($this->request->input('after'));
            if ($after !== null && $after > 0) $f['after'] = $after;
        }
        return $f;
    }

    /**
     * Columns an admin may write. BLOBs are always excluded (binary data
     * cannot round-trip through trimmed text inputs), and so is created_at
     * (auto-filled). On edit, the leading key column and *_at timestamps are
     * excluded too. On create, only what the database fills itself stays
     * out: an INTEGER PRIMARY KEY rowid alias that is not also a foreign
     * key (user_prefs.user_id must be chosen), and *_at columns that are
     * nullable or have a default. A text key, every column of a composite
     * key, and a required timestamp like expires_at come from the form.
     *
     * @return list<array<array-key, mixed>>
     */
    private function editable(string $table, bool $creating): array
    {
        $columns = $this->schema->columns($table);
        $keyColumns = count(array_filter($columns, static fn(array $c): bool => (int) $c['pk'] > 0));
        $foreign = $creating ? $this->schema->foreignKeyColumns($table) : [];
        return array_values(array_filter($columns, static function (array $c) use ($creating, $keyColumns, $foreign): bool {
            if (strtoupper((string) $c['type']) === 'BLOB' || $c['name'] === 'created_at') return false;
            $timestamp = str_ends_with($c['name'], '_at');
            if (!$creating) return (int) $c['pk'] !== 1 && !$timestamp;
            $autoId = (int) $c['pk'] === 1 && $keyColumns === 1 && strtoupper((string) $c['type']) === 'INTEGER'
                && !in_array($c['name'], $foreign, true); // a rowid alias that references a parent row must be chosen, not invented
            return !$autoId && (!$timestamp || ((int) $c['notnull'] === 1 && $c['dflt_value'] === null));
        }));
    }

    /**
     * The confirm page's dl: the row's first three human-meaningful columns,
     * the ones the panel never edits (pk, password, BLOB) excluded. Values are
     * display strings; null stays null so the view can render its em dash.
     *
     * @param array<array-key, mixed> $row
     * @return list<array{label:string,value:?string}>
     */
    private function rowPreview(string $table, array $row): array
    {
        $out = [];
        foreach ($this->schema->columns($table) as $c) {
            $name = (string) $c['name'];
            if ((int) $c['pk'] === 1 || $name === 'password_hash' || strtoupper((string) $c['type']) === 'BLOB') continue;
            if (!array_key_exists($name, $row)) continue;
            $out[] = ['label' => $name, 'value' => $row[$name] === null ? null : (string) $row[$name]];
            if (count($out) === 3) break;
        }
        return $out;
    }

    /**
     * The editable columns, each with a 'required' flag the form view and
     * formData() share. Two things make a column required. A key column
     * without a default, on create: SQLite would store NULL in a non-INTEGER
     * key. And a NOT NULL column the database will not fill: SQLite applies a
     * DEFAULT only when an INSERT leaves the column out, and an UPDATE has no
     * way to ask for it. So a NOT NULL column with a default is optional on
     * create (blank is left out, the default applies) and, on update,
     * optional only when that default is '' (blank writes it). 'blank' is
     * that outcome for the form's hint: the DEFAULT's SQL text, or null.
     *
     * @return list<array<array-key, mixed>>
     */
    private function formColumns(string $table, bool $creating): array
    {
        return array_map(static function (array $c) use ($creating): array {
            $default = $c['dflt_value'];
            $keyWithoutDefault = $creating && (int) $c['pk'] > 0 && $default === null;
            $notNullUnfilled = (int) $c['notnull'] === 1
                && ($default === null || (!$creating && $default !== "''"));
            $c['required'] = $keyWithoutDefault || $notNullUnfilled;
            // what a blank field gets, for the form's hint: the DEFAULT (create only), '' or nothing to say
            $c['blank'] = $c['required'] ? null
                : ($creating && $default !== null ? $default
                : (!$creating && (int) $c['notnull'] === 1 && $default === "''" ? "''" : null));
            return $c;
        }, $this->editable($table, $creating));
    }

    /**
     * Collect + validate form input against PRAGMA metadata.
     * Conventions: is_* INTEGER columns are checkboxes (absent = 0);
     * password_hash is write-only (blank on update = keep, non-blank = password_hash());
     * blank fields follow formColumns(): required is a 422, a nullable column
     * gets NULL, a NOT NULL one is left to its default on create and gets ''
     * on update;
     * created_at is auto-filled on create when the column exists.
     * @return array{0: array<string,mixed>, 1: ?string, 2: ?string} [data, error, the field the error names]
     */
    private function formData(string $table, bool $creating): array
    {
        $data = [];
        foreach ($this->formColumns($table, $creating) as $col) {
            $name = $col['name'];
            if (str_starts_with($name, 'is_')) {
                $data[$name] = $this->request->postStr($name) !== '' ? 1 : 0;
                continue;
            }
            if ($name === 'password_hash') {
                $plain = $this->request->postStr($name);
                if (str_contains($plain, "\0")) {
                    return [[], 'password cannot contain a NUL byte', $name]; // password_hash() would throw
                }
                if ($plain !== '') {
                    $data[$name] = password_hash($plain, PASSWORD_DEFAULT);
                } elseif ($creating) {
                    return [[], 'password is required', $name];
                }
                continue; // blank on update: keep the existing hash
            }
            $value = $this->request->str($name);
            if ($value !== '') {
                $data[$name] = $value;
            } elseif ($col['required']) {
                return [[], "{$name} is required", $name];
            } elseif ((int) $col['notnull'] !== 1) {
                $data[$name] = null;
            } elseif (!$creating) {
                $data[$name] = '';
            } // blank NOT NULL on create: left out of the INSERT so its DEFAULT applies
        }
        if ($creating) {
            foreach ($this->schema->columns($table) as $col) {
                if ($col['name'] === 'created_at') $data['created_at'] = date('c');
            }
        }
        return [$data, null, null];
    }
}
