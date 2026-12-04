<?php // src/Database.php

declare(strict_types=1);
namespace Kip;

final class Database
{
    private \PDO $pdo;

    /** The DSN exactly as constructed: read-only surfaces (the admin SQL browser, kip db) derive their file path from it. */
    private readonly string $dsn;

    /** @var null|callable(string):void */
    private $onQuery = null;

    /** Transaction nesting depth: 0 = no framework transaction, N = N-1 open SAVEPOINTs. */
    private int $txDepth = 0;

    public function __construct(string $dsn, ?string $user = null, ?string $pass = null)
    {
        $this->dsn = $dsn;
        $this->pdo = new \PDO($dsn, $user, $pass, [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        if (str_starts_with($dsn, 'sqlite:')) {
            $this->pdo->exec('PRAGMA journal_mode = WAL');      // D3: concurrent readers alongside a writer
            // WAL lets readers proceed alongside one writer, but a SECOND writer
            // still collides on the write lock. A bounded wait converts
            // intermittent write collisions into serialization, which is what
            // every multi-writer consumer (FPM + cron) needs. The value (5s)
            // matches what concurrent consumers already chose for themselves
            // (the Cloud Registry sets the same), and the explicit pragma
            // replaces PDO sqlite's implicit driver default (60s) with a
            // stated contract instead of driver folklore.
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /** The configured DSN, for introspection that must not re-run the constructor's pragmas. */
    public function dsn(): string { return $this->dsn; }

    /**
     * The server/library version PDO cached at connect (ATTR_SERVER_VERSION):
     * sqlite reports the SQLite library, pgsql the server. No query is sent,
     * so boot-time capability checks cost nothing per request.
     */
    public function serverVersion(): string
    {
        return (string) $this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
    }

    public function onQuery(callable $listener): void { $this->onQuery = $listener; }

    /**
     * @param array<array-key, mixed> $params positional or named PDO bindings; a
     *        list value expands to one bound placeholder per item (`IN (?)` with
     *        `[[1, 2]]` runs as `IN (?, ?)`). Without a list, the SQL and params
     *        reach PDO unchanged.
     */
    public function query(string $sql, array $params = []): \PDOStatement
    {
        foreach ($params as $param) {
            if (is_array($param)) { // a loop, not array_filter(): this runs on every query
                [$sql, $params] = self::expandLists($sql, $params);
                break;
            }
        }
        if ($this->onQuery !== null) { ($this->onQuery)($sql); }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * Rewrite placeholders that carry a list, in code chunks only: a ? or
     * :name inside a string literal, quoted identifier, or comment is text,
     * never a binding. Every item stays a bound value.
     *
     * @param  array<array-key, mixed> $params
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    private static function expandLists(string $sql, array $params): array
    {
        if (array_is_list($params)) {
            return self::expandPositional($sql, $params);
        }
        if (array_filter(array_keys($params), 'is_string') === []) {
            throw new \InvalidArgumentException('Positional parameters must be a list (keys 0, 1, 2, ...); use array_values() to renumber after unset().');
        }
        return self::expandNamed($sql, $params);
    }

    /**
     * @param  list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    private static function expandPositional(string $sql, array $params): array
    {
        $out = '';
        $flat = [];
        $index = 0;
        foreach (self::sqlChunks($sql) as [$isCode, $chunk]) {
            if (!$isCode) { $out .= $chunk; continue; }
            $out .= preg_replace_callback('/\?\?|\?/', function (array $m) use ($params, &$flat, &$index): string {
                if ($m[0] === '??') return '??'; // PDO's escaped literal ?, not a placeholder
                if (!array_key_exists($index, $params)) {
                    throw new \InvalidArgumentException(sprintf(
                        'The SQL has more ? placeholders than the %d parameter(s) given.', count($params)
                    ));
                }
                $value = $params[$index++];
                if (!is_array($value)) { $flat[] = $value; return '?'; }
                $items = self::checkedList((string) $index, $value);
                array_push($flat, ...$items);
                return implode(', ', array_fill(0, count($items), '?'));
            }, $chunk);
        }
        if ($index !== count($params)) {
            throw new \InvalidArgumentException(sprintf(
                'The SQL has %d ? placeholder(s) but %d parameter(s) were given.', $index, count($params)
            ));
        }
        return [$out, $flat];
    }

    /**
     * :ids with a list becomes :ids__0, :ids__1, ... Keys may be given with or
     * without the leading colon, as PDO allows. The lookbehind skips :: casts.
     *
     * @param  array<array-key, mixed> $params
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    private static function expandNamed(string $sql, array $params): array
    {
        $lists = [];
        $flat = [];
        $given = [];
        foreach ($params as $key => $value) {
            $name = ltrim((string) $key, ':');
            $given[$name] = true;
            if (is_array($value)) {
                $lists[$name] = self::checkedList(":{$name}", $value);
            } else {
                $flat[$key] = $value;
            }
        }
        $used = [];
        $out = '';
        foreach (self::sqlChunks($sql) as [$isCode, $chunk]) {
            if (!$isCode) { $out .= $chunk; continue; }
            $out .= preg_replace_callback('/(?<![:\w]):([A-Za-z_]\w*)/', function (array $m) use ($lists, $given, &$flat, &$used): string {
                $name = $m[1];
                if (!isset($lists[$name])) return $m[0];
                $used[$name] = true;
                $names = [];
                foreach ($lists[$name] as $i => $item) {
                    $expanded = "{$name}__{$i}";
                    if (isset($given[$expanded])) {
                        throw new \InvalidArgumentException("Expanding :{$name} would create :{$expanded}, which is already a parameter; rename one of them.");
                    }
                    $flat[":{$expanded}"] = $item;
                    $names[] = ":{$expanded}";
                }
                return implode(', ', $names);
            }, $chunk);
        }
        foreach (array_keys($lists) as $name) {
            if (!isset($used[$name])) {
                throw new \InvalidArgumentException("List parameter :{$name} does not appear in the SQL.");
            }
        }
        return [$out, $flat];
    }

    /**
     * @param  array<array-key, mixed> $value
     * @return list<mixed>
     */
    private static function checkedList(string $name, array $value): array
    {
        if ($value === []) {
            throw new \InvalidArgumentException("Parameter {$name} is an empty list; IN () is not valid SQL on every database. Return early when the list is empty.");
        }
        if (!array_is_list($value)) {
            throw new \InvalidArgumentException("Parameter {$name} is an array with keys; a list parameter must be a plain list such as [1, 2, 3].");
        }
        foreach ($value as $item) {
            if ($item !== null && !is_scalar($item)) {
                throw new \InvalidArgumentException("Parameter {$name} holds an item of type " . get_debug_type($item) . '; list items must be strings, numbers, booleans, or null.');
            }
        }
        return $value;
    }

    /**
     * Split SQL into code chunks (true) and literal or comment chunks (false),
     * in order. Literals: '...' strings, "..." and `...` identifiers, each
     * escaped by doubling its quote. Comments: -- to end of line, and block
     * comments. An unterminated literal or comment runs to the end.
     *
     * @return list<array{0: bool, 1: string}>
     */
    private static function sqlChunks(string $sql): array
    {
        $chunks = [];
        $len = strlen($sql);
        $start = 0;
        $i = 0;
        while ($i < $len) {
            // Jump to the next byte the scanner branches on: ' " ` - /
            $i += strcspn($sql, "'\"`-/", $i);
            if ($i >= $len) break;
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($c === "'" || $c === '"' || $c === '`') {
                $end = $i + 1;
                while ($end < $len) {
                    if ($sql[$end] !== $c) { $end++; continue; }
                    if (($sql[$end + 1] ?? '') === $c) { $end += 2; continue; } // doubled quote escapes itself
                    $end++;
                    break;
                }
            } elseif ($c === '-' && $next === '-') {
                $nl = strpos($sql, "\n", $i);
                $end = $nl === false ? $len : $nl;
            } elseif ($c === '/' && $next === '*') {
                $close = strpos($sql, '*/', $i + 2);
                $end = $close === false ? $len : $close + 2;
            } else {
                $i++; // a lone - or /, ordinary code
                continue;
            }
            if ($i > $start) $chunks[] = [true, substr($sql, $start, $i - $start)];
            $chunks[] = [false, substr($sql, $i, $end - $i)];
            $i = $start = $end;
        }
        if ($start < $len) $chunks[] = [true, substr($sql, $start)];
        return $chunks;
    }

    /**
     * @param  array<array-key, mixed>     $params
     * @return list<array<array-key, mixed>>  every matching row, FETCH_ASSOC
     */
    public function all(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /**
     * @param  array<array-key, mixed>    $params
     * @return array<array-key, mixed>|null  the first row, or null when none matched
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function lastInsertId(): string
    {
        // PDO::lastInsertId() is string|false: a driver that cannot report an
        // id returns false. Coerce so the declared return type is the truth.
        return (string) $this->pdo->lastInsertId();
    }

    /**
     * Begin a transaction, or nest inside the one already open: a nested begin
     * opens a SAVEPOINT, its commit releases it, its rollBack undoes only its
     * own work. Framework code that must be atomic (Auth::createReset(),
     * Auth::resetPassword(), PageCache::put(), the Migrator) is therefore safe
     * inside a caller's transaction instead of failing with "There is already
     * an active transaction". Savepoints run on the raw PDO handle so they
     * never fire the onQuery tap: they are not table reads or writes.
     */
    public function begin(): void
    {
        // A driver-side implicit commit (the MySQL DDL class) already ended the
        // transaction; forget the depth so this begin() starts a real one
        // instead of a bare SAVEPOINT. Unreachable on SQLite, defensive.
        if ($this->txDepth > 0 && !$this->pdo->inTransaction()) {
            $this->txDepth = 0;
        }
        if ($this->txDepth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT kip_sp' . $this->txDepth);
        }
        $this->txDepth++;
    }

    public function commit(): void
    {
        if ($this->txDepth === 0) {
            $this->pdo->commit(); // unmatched: PDO's own exception, as before
            return;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT kip_sp' . $this->txDepth);
        }
    }

    /**
     * After ROLLBACK TO SAVEPOINT the savepoint stays defined, so a later
     * begin() at the same depth legally redefines it; depth counts nesting
     * levels, not live savepoint names.
     */
    public function rollBack(): void
    {
        if (!$this->pdo->inTransaction()) {
            // A driver-side auto-rollback (the MySQL deadlock class) already ended
            // the transaction; forget the depth so the next begin() starts a real
            // one instead of a bare SAVEPOINT. Unreachable on SQLite, defensive.
            $this->txDepth = 0;
            return; // unmatched rollback stays a no-op
        }
        if ($this->txDepth === 0) {
            // Only reachable when a commit() already decremented and then failed;
            // the transaction is still open, so unwind it completely.
            $this->pdo->rollBack();
            return;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT kip_sp' . $this->txDepth);
        }
    }

    /** Current nesting depth: 0 = no framework transaction open. */
    public function transactionDepth(): int { return $this->txDepth; }

    /** Unwind nested transactions (savepoint per level) until depth == $depth. */
    public function rollBackToDepth(int $depth): void
    {
        while ($this->txDepth > $depth) $this->rollBack();
    }

    /** Multi-statement execution (SQL-file migrations). Tapped like query() so cache tagging stays honest. */
    public function exec(string $sql): void
    {
        if ($this->onQuery !== null) { ($this->onQuery)($sql); }
        $this->pdo->exec($sql);
    }
}
