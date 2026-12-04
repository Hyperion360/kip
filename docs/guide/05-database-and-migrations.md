# 5. Database and migrations

## The `Database` API

`Kip\Database` (`src/Database.php`) wraps a single PDO connection:
prepared statements only, no query builder, no ORM:

```php
$db->query(string $sql, array $params = []): \PDOStatement;   // any statement
$db->all(string $sql, array $params = []): array;              // fetchAll(), assoc rows
$db->one(string $sql, array $params = []): ?array;              // first row, or null
$db->lastInsertId(): string;
$db->begin(): void;                                             // transaction, or SAVEPOINT if one is open
$db->commit(): void;
$db->rollBack(): void;
```

```php
$posts = $db->all('SELECT * FROM posts WHERE published = ? ORDER BY created_at DESC', [1]);
$post  = $db->one('SELECT * FROM posts WHERE id = ?', [$id]);
$db->query('INSERT INTO posts (title, body, created_at) VALUES (?, ?, ?)', [$title, $body, date('c')]);
$id = $db->lastInsertId();
```

Every call goes through `query()`, which always prepares before executing
. **there is no raw-execute path**, so string-concatenated SQL is not just
discouraged, it isn't the API surface at all. Bind values as `?`
placeholders; PDO handles quoting.

`PDO::ATTR_ERRMODE` is set to `PDO::ERRMODE_EXCEPTION` and the default
fetch mode to `PDO::FETCH_ASSOC`. A failed query throws `PDOException`
rather than returning `false` silently, and every row comes back as an
associative array (`$row['title']`, not `$row[0]`).

Transactions nest via savepoints. A `$db->begin()` inside an already-open
transaction opens a SAVEPOINT instead of failing; the matching `commit()`
releases it, and `rollBack()` inside a nest undoes only that level's work.
Framework internals that need atomicity (password resets, the page cache
write, migrations) call `begin()` themselves, so they run safely inside
your app's transaction instead of throwing "There is already an active
transaction".

The nesting depth lives in a counter in `Database` itself, not in
`PDO::inTransaction()`. The driver flag is used only as a guard, because
what it reports differs by driver once a driver-side event ends the real
transaction behind the counter's back (on MySQL, DDL implicitly commits
and a deadlock rolls back automatically). Left unguarded: on MySQL the
drift fails loud, the next savepoint `RELEASE` or `ROLLBACK TO` targets a
savepoint whose transaction has already ended and does not exist; on
SQLite a bare `SAVEPOINT` outside a transaction quietly starts a new one,
so the drift self-heals; on PostgreSQL the flag reads the actual server
state, so the guard sees the drift directly. `begin()` and `rollBack()`
therefore check the flag and reset the depth when the driver says no
transaction is open, never issuing a savepoint with no transaction to
live in. In app code, prefer `transactionDepth()` over
`PDO::inTransaction()` for the same reason.

### Lists in a query

Pass a list as one parameter and Kip expands it into one bound placeholder
per item:

```php
$posts = $db->all('SELECT * FROM posts WHERE id IN (?)', [[3, 7, 9]]);
// runs: SELECT * FROM posts WHERE id IN (?, ?, ?) with 3, 7, 9 bound

$posts = $db->all('SELECT * FROM posts WHERE author_id IN (:ids)', ['ids' => $authorIds]);
```

Every item is bound, never pasted into the SQL. An empty list throws, since
`IN ()` is a syntax error on MySQL and Postgres: return early when you have
nothing to look up. Items must be strings, numbers, booleans, or null. A
`?` or `:name` inside a quoted string or a comment is left alone; write
quotes inside a literal by doubling them (`'it''s'`), since a
backslash-escaped quote is not recognized. Without a list parameter, your
SQL reaches the driver unchanged.

The scanner that finds those literals and comments is deliberately small,
and it only runs when a list parameter is present. It does not recognize
PostgreSQL dollar-quoted strings (`$$...$$`) or escape strings (`E'...'`),
MySQL backslash-escaped quotes or `#` comments, or nested block comments
(the first `*/` ends the comment). It treats any `--` as a comment start,
although MySQL requires a space after `--`. A `?` or `:name` inside one of
those constructs is misread. In positional form the call usually throws a
count error, from Kip or from the driver; a misread that happens to line up
with the driver runs correctly, and no value is ever bound to the wrong
placeholder. In named form the name is rewritten without an error: the
bound values stay correct, but the literal or comment text changes. So keep list
placeholders out of dollar-quoted strings, `E'...'` strings, backslash-escaped
quotes, `#` comments, nested block comments, and `--` comments with no
following space.

Lists are not chunked, and each item is one bound parameter. PostgreSQL
rejects more than 65535 parameters ("number of parameters must be between 0
and 65535"), and SQLite 3.32+ allows 32766, so split a very long list
yourself or load it into a temporary table.

## SQLite by default, MySQL/Postgres if you want them

`Database`'s constructor takes a PDO DSN string directly:

```php
new Kip\Database('sqlite:' . __DIR__ . '/app/data.sqlite');
new Kip\Database('mysql:host=localhost;dbname=myapp');
new Kip\Database('pgsql:host=localhost;dbname=myapp');
```

When the DSN starts with `sqlite:`, the constructor also runs `PRAGMA
journal_mode = WAL` (concurrent readers alongside a writer, the proven setup
for small-to-medium apps) and `PRAGMA
foreign_keys = ON` (SQLite doesn't enforce foreign keys unless told to.
`ON DELETE CASCADE` in a migration is inert without this).

**Separate credentials.** A MySQL DSN cannot embed the username and password
the way SQLite and Postgres DSNs can, so `config.php` accepts `user` and
`pass` keys next to `dsn`, for every database slot (`db`, `log_db`,
`cache_db`). `Kip\App` forwards them to the PDO constructor:

```php
'db' => [
    'dsn'  => 'mysql:host=localhost;dbname=myapp',
    'user' => 'myapp_user',
    'pass' => '...',
],
```

Connecting is the easy part. SQLite remains the default Kip is built and
tested against, and several batteries assume it: the auth throttle and log
pruning compare instants with SQLite's `julianday()`, backups use
`VACUUM INTO`, the admin panel introspects schema through `PRAGMA
table_info` and `sqlite_master`, and the atomic-migration guarantee leans on
SQLite's transactional DDL (MySQL DDL commits implicitly, so a failed
migration there can leave partial state). If you switch the app database to
MySQL, plan for those four; the logs and cache databases can stay SQLite.

## Migrations

A migration is a file under `app/migrations/` returning an anonymous class
extending `Kip\Migrations\Migration` (`src/Migrations/Migration.php`):

```php
<?php // app/migrations/003_create_posts.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        $db->query('CREATE TABLE posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            created_at TEXT NOT NULL
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE posts'); }
};
```

`up()` and `down()` both just run SQL through `Database`, same API as
everywhere else in the app.

### Numbering

Every `.php` and `.sql` file in `{app_dir}/migrations/` is a migration
(dotfiles are skipped), and they **run sorted by filename**. That's why
every migration is named `NNN_description.php`
with a zero-padded, monotonically increasing number: lexical sort and
chronological order agree. There's no separate timestamp or dependency
graph; the filename *is* the ordering.

`migrate` refuses to run, rather than applying a partial batch, when the
directory exists but cannot be read, when two migrations share a name
(`002_x.php` and `002_x.sql`), or when an entry named like a migration is
not a regular file (a directory, or a symlink whose target is gone). A
missing migrations directory is not an error: there is nothing to run.

Feature folder migrations (`app/Features/<Name>/migrations/`, see
[chapter 3](03-controllers.md)) join the same ledger: one global sort across
every directory, so `NNN` numbers are unique app-wide and a migration name
may exist in only one directory. `bin/kip migrate` reads them all.

### Running them

```bash
php bin/kip migrate
```

`Kip\Migrations\Migrator::migrate()` (`src/Migrations/Migrator.php`)
creates a `_migrations` tracking table if it doesn't exist
(`name TEXT PRIMARY KEY, batch INTEGER, run_at TEXT`), finds every
migration file whose `name` (basename without extension) isn't already in
that table, runs it, and records it. All migrations run in a single
`migrate` invocation share one incrementing **batch** number.
Already-applied migrations are silently skipped, which is what makes
`bin/kip migrate` safe to run on every deploy regardless of whether that
deploy actually added a migration (see [chapter 10](10-deployment.md)).

### SQL-file migrations

Pure-DDL migrations can be plain SQL, a `NNN_name.sql` file with `-- up`
and (optionally) `-- down` marker lines:

```sql
-- app/migrations/005_create_tags.sql
-- up
CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
CREATE INDEX idx_tags_name ON tags (name);
-- down
DROP TABLE tags;
```

`.php` and `.sql` files interleave by name and share the same ledger
(a `006_b.php` runs after a `005_a.sql`); a name may not exist as both.
The PHP class remains the escape hatch for data migrations that need
logic. `-- up` is mandatory, `-- down` is optional, but a `.sql`
migration without one cannot be rolled back (the run fails with an
error rather than guessing).

### Every migration runs in a transaction

SQLite's DDL is transactional, and `Migrator` exploits it: each migration
(and its ledger row) commits atomically or rolls back entirely. A
migration that fails partway through leaves **nothing** applied and
**nothing** recorded, no half-created tables, no phantom ledger entries,
and re-running `migrate` starts it again from scratch. The error message
names the migration and the underlying SQLite error.

```bash
php bin/kip rollback
```

`Migrator::rollback()` finds the highest batch number in `_migrations`,
runs `down()` for every migration in that batch **in reverse filename
order**, and deletes their `_migrations` rows. It only ever undoes the most
recent batch, there's no "rollback to migration N", so if you want a
narrower rollback, migrate in smaller batches.

### What isn't here (yet)

There's no schema-diffing. You write the `up`/`down` yourself, which is
the deliberate code-first stance ([design
decisions](../design-decisions.md)). Write idempotent-safe DDL where you
can (`CREATE TABLE IF NOT EXISTS` is a defensive habit worth keeping even
though the transaction + tracking table normally prevent bad states), and
test a migration against a copy of your data before running it in
production.

## How it works

`bin/kip migrate` also prunes the audit log to its configured retention
before running migrations (see [chapter 9](09-audit-log.md)). That's a
CLI convenience, not something `Migrator` itself does. `Migrator` and
`Database` know nothing about each other beyond the constructor injection;
you could point a `Migrator` at any `Database` instance, including one
that isn't your app's main database, if you ever needed a second migrated
store.
