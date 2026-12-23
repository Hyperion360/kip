# 12. The admin panel

Kip ships an auto-CRUD admin panel: point it at your database and
every user table gets a browser, a create form, an edit form, and a
delete button, no code generation, nothing configured per table. The
panel reads the live SQLite schema (`sqlite_master` for the table
list, `PRAGMA table_info` for columns) and derives the rest from
conventions. There is no JavaScript: 9 plain-PHP templates and one inline stylesheet
(`src/Admin/views/layout.php`), and no build step. Light and dark themes
and the sub-800px layout are CSS; the only state the browser holds is a
`kip_theme` cookie.

## Enabling it

**1. The config key.** In `config.php`:

```php
'admin' => ['enabled' => true],   // /admin CRUD panel, gate: users.is_admin = 1
```

Absence of the key (or of `db.dsn`) means the routes are never
registered. `/admin` is a plain 404, not a hidden login screen.

**2. The migrations.** `003_add_users_is_admin.php` adds the gate
column, and `011_check_users_is_admin.sql` (`012` in the blog) rebuilds
it with a CHECK that makes the database refuse any value but integer 0
or 1:

```sql
CHECK (typeof(is_admin) = 'integer' AND is_admin IN (0, 1))
```

An app made from an older skeleton copies that file in, as
[adding the is_admin check to an existing app](#adding-the-is_admin-check-to-an-existing-app)
shows.

Run `php bin/kip migrate` first ([chapter 5](05-database-and-migrations.md)).

**3. An admin user.** `user:create` takes an `--admin` flag:

```
$ php bin/kip user:create a@example.com --admin
Password (input hidden):
User a@example.com created (admin).
```

Usage: `kip user:create <email> [password] [--admin]`; omit the
password and the prompt hides input ([chapter 8](08-cli.md)).

## URLs

| URL | Method | What it does |
|---|---|---|
| `/admin` | GET | table list with row counts |
| `/admin/browse/<table>` | GET | rows, 50 per page, newest rowid first |
| `/admin/create/<table>` | GET | blank form |
| `/admin/store/<table>` | POST | insert, redirect to browse |
| `/admin/edit/<table>/<rowid>` | GET | edit form for one row |
| `/admin/update/<table>/<rowid>` | POST | update, redirect to browse |
| `/admin/delete/<table>/<rowid>` | POST | delete, redirect to browse |
| `/admin/logs` | GET | audit-log viewer, filters + cursor paging, read only |
| `/admin/mail` | GET | dev-only preview of the `log` mail transport |
| `/admin/theme` | POST | set the appearance cookie (`light`/`dark`, `auto` clears it), redirect back |

Rows are addressed by SQLite **rowid**, never by primary-key value. An
email PK (`a@b.com`) could never survive the router's `[a-z0-9_-]`
URL-segment whitelist anyway. `Router::match()` rejects the `@`
before any controller runs. Consequence: `WITHOUT ROWID` tables are
unsupported, stated plainly.

## Field conventions

- **Keys and `*_at` columns are set once, on create.** The edit form
  never shows the leading primary-key column or a `*_at` column, and
  update never accepts them from input. On create, the form leaves out
  only what the database fills itself: an `INTEGER PRIMARY KEY` id
  that is not also a foreign key (`user_prefs.user_id` is asked for),
  `created_at` (auto-filled with `date('c')` when the column exists),
  and `*_at` columns that are nullable or have a default. A text key
  (`settings.key`), every column of a composite key, and a required
  timestamp like `expires_at` come from the form, and a key column
  without a default is required there, since SQLite would otherwise
  store a `NULL` key. The edit form's side note lists those set-once
  values for the row being edited.
- **A failed save shows the form again.** Any 422 from create or edit
  re-renders the same form inside the panel, with the error on top and
  every typed value kept, except a typed password. A field the error
  names, such as a blank required one, is marked `aria-invalid` and
  focused.
- **Fields say what a blank gets.** On create, a field with a default
  reads "Leave blank for the default", followed by the default's SQL
  text, and one whose default is `''` reads "Leave blank to save it
  empty". A foreign-key field names the table it must match, and a
  `*_at` field shows the ISO 8601 form Kip itself writes.
- **A constraint the form cannot check is a 422, not a 500.** A
  duplicate `UNIQUE` value, a foreign key with no parent row, a failed
  `CHECK`, or text sent to an `INTEGER PRIMARY KEY` returns SQLite's own
  message (`UNIQUE constraint failed: settings.key`) and writes nothing.
- **`is_*` columns render as checkboxes.** Checked writes `1`;
  unchecked/absent writes `0`. The panel reads an unticked (hence
  unsubmitted) checkbox as zero.
- **`password_hash` is write-only.** Browse shows `••••`, edit renders
  an empty password field ("leave blank to keep current"), the stored
  hash is never sent to the browser. Blank on update keeps it;
  non-blank goes through `password_hash()`. Required on create.
- **`body`, `content`, `description`, `notes`** render as textareas;
  other `INTEGER` columns as number inputs; everything else as text.
- **`NOT NULL` columns without a default are required**, an empty
  submission is a 422 naming the field.
- **A blank field never sends `NULL` to a `NOT NULL` column.** On
  create, a blank `NOT NULL` column with a default is left out of the
  `INSERT`, so SQLite applies the default. On update SQLite cannot
  restore a default: a blank column whose default is `''` writes
  `''`, and any other `NOT NULL` column is required (the edit form
  marks it). A blank nullable column writes `NULL`.

## The security model

The panel is **default-deny, fail-closed**. Every action
carries `#[Auth]` (a guest is redirected to login), then calls the
single guard, `AdminController::deny()`. Actions never inline their
own checks. `deny()` reads `is_admin` from the `users` row matching
the session's `user_id`, and the value must be **explicitly 1**: the
integer 1, the string `'1'` some drivers return in its place, or
`true` from a PostgreSQL `BOOLEAN` column. The value is compared,
never cast, so text such as `'1x'` and a decimal such as `1.9` deny
even though PHP would cast both to 1. A missing `users` table, a
missing `is_admin` column (both surface as a caught `PDOException`), a
missing row, `NULL`, or a plain `0` all deny with 403. No error path
opens the gate. The edit form's `is_admin` checkbox and the Yes/No
chip on the browse and data pages read the value the same way, so they
show yes only for a user the gate admits. The flag is re-read from the
database every request, never cached in the session, so de-admining a
user takes effect on their next request.

The database is the second lock: the migration's CHECK refuses every
`is_admin` write but integer 0 or 1, so a stray `'1x'` never reaches the
gate at all. In a column declared some other way, such as `REAL`
storing 1.0 or a MySQL `DECIMAL` returning `'1.00'`, the gate denies the
value, because it is not exactly 1. Bind 0 or 1 when your own code
writes the flag: PDO binds PHP `false` as an empty string, which the
CHECK refuses.

Table names never reach SQL unchecked. Every URL-supplied table must
pass `Schema::has()`, membership in `sqlite_master`, minus the
framework's `_migrations` ledger and SQLite's `sqlite_*` internals.
*before* any query mentions it; anything else is a 404 (`sqlite_master`
itself included). Column names come only from `PRAGMA table_info` via
`Schema::columns()`; request input supplies values, never field names.

All three write routes (`store`, `update`, `delete`) are `#[Post]` and
`#[Auth]`, so the session-bound CSRF token is mandatory in the POST
body. Missing or wrong `_token` is a flat 403 (the authenticated lane
from [chapter 6](06-security.md)). Password-reset tokens travel in
URLs, so `App::handle()` rewrites `/auth/reset/<token>` paths to
`<redacted>` before the audit log sees them
([chapter 9](09-audit-log.md)). Raw tokens never persist.

## Adding the is_admin check to an existing app

The skeleton is a template, so an app made before the CHECK shipped
keeps its unchecked column until it gains the migration. SQLite cannot
add a CHECK to a column in place, so the migration swaps in a checked
column and copies the flag across. Copy the skeleton's
`app/migrations/011_check_users_is_admin.sql` into your app's
`app/migrations/` under the next number, for example
`012_check_users_is_admin.sql`, and run `php bin/kip migrate`. The file
holds exactly this SQL:

```sql
-- up
ALTER TABLE users ADD COLUMN is_admin_checked INTEGER NOT NULL DEFAULT 0
    CHECK (typeof(is_admin_checked) = 'integer' AND is_admin_checked IN (0, 1));
UPDATE users SET is_admin_checked = 1
    WHERE (typeof(is_admin) = 'integer' AND is_admin = 1)
       OR (typeof(is_admin) = 'text' AND is_admin = '1');
ALTER TABLE users DROP COLUMN is_admin;
ALTER TABLE users RENAME COLUMN is_admin_checked TO is_admin;
-- down
ALTER TABLE users ADD COLUMN is_admin_unchecked INTEGER NOT NULL DEFAULT 0;
UPDATE users SET is_admin_unchecked = is_admin;
ALTER TABLE users DROP COLUMN is_admin;
ALTER TABLE users RENAME COLUMN is_admin_unchecked TO is_admin;
```

The copy keeps exactly the users the gate admits today and stores 0 for
every other value, so no one gains or loses the panel. A stored `'1x'`
becomes 0 and stays 0 after a rollback. It needs SQLite 3.35 or newer
(for `DROP COLUMN`), and it fails if an index, view, or trigger names
`users.is_admin`; drop those first and recreate them after.

## Lockout recovery

If the last admin unchecks their own `is_admin` box (one missed
checkbox on the edit form) or deletes their own row, the panel is
locked out. The CLI is the way back: run
`php bin/kip user:create <email> --admin` from the shell. This
creates a *new* user. On an existing email, `user:create` fails
with a UNIQUE violation and exits 1; it cannot re-promote one.

## The logs viewer

`/admin/logs` is a read-only viewer over the audit log
([chapter 9](09-audit-log.md)). Same gate as the rest of the panel
(`#[Auth]` plus `deny()`, an admin session only), the same styling,
and one SELECT per view against `logs.sqlite`: the log window itself is
never read from your content database. Like every panel page it also
runs the shared frame's gate query and per-table sidebar counts against
the content database (see "Appearance and responsive layout" below).
The panel header links to it from every page.

It requires the `log_db` config. An app without it gets a 403 naming the
key, because there is no audit database to read.

Rows are newest first, 50 per page: id, timestamp, method, path, status,
duration, ip, and user (rows without one show `guest`). The row is the
whole record, so there is no detail view and no write path: the viewer
never inserts, updates, or deletes, and a POST to `/admin/logs` is a 405.
Retention ([chapter 9](09-audit-log.md)) owns deletion; the viewer shows
whatever is still there.

Filters, in any combination, carried through every pager link:

| Filter | Meaning |
|---|---|
| `method` | exact verb: GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS |
| `status` | status class: 2xx, 3xx, 4xx, 5xx |
| `path` | prefix match, case-insensitive; `%` and `_` match literally |
| `user_id` | exact user id (`0` is a real id, not a guest marker) |
| `guests` | checkbox: only rows with no user id |

Pagination is cursor-based, not page numbers. Next shows the next older
50, Prev the next newer 50, Newest resets to the top. A cursor is an id
boundary, so retention deleting rows around it is harmless: a link whose
rows are gone opens an empty table with the Newest link, never an error.
One edge is stated plainly: a Prev page offers its Next link without
probing older rows first, because that probe would cost the one-query
budget, so it can land on an empty window.

The window query stays a seek: `id <= <bound>` (or `id < <cursor>` /
`id > <cursor>`) is answered by walking the INTEGER PRIMARY KEY, so
`EXPLAIN QUERY PLAN` reports a `SEARCH` with no `SCAN` and no temporary
sort for every filter combination. That is also why the viewer adds no
indexes: the audit INSERT on every request stays exactly as cheap as
before. A filter matching nothing walks the retained window once;
retention bounds that cost.

## The mail preview

`/admin/mail` shows what the `log` mail transport wrote, newest first:
recipient, subject, date, and body, with `http` and `https` links
clickable, so you can follow a password-reset link straight from the
panel. A message sent with an HTML part shows its plain-text part; the
HTML is never rendered. It reads the last 1 MiB of the file and shows at most 50
messages; older ones stay in the file. If the newest message alone is
larger than that window, the page says so and points you at the file.

It exists only when `env` is `dev`, `mail.transport` is `log`, and `base_url` names this machine (`localhost`, a `*.localhost` or `*.test` name, or a loopback address). Anywhere
else it answers 404, and the sidebar shows no link to it, because the log
holds live reset tokens. The page says so in a warning above the
messages. The `base_url` check is a second lock: a deployed server normally sets its real domain there, since emailed links and the OAuth redirect URI are built from it, so the preview stays off even if `env` was left on `dev`. It cannot help a server that never set `base_url`, so keep `env` off `dev` on any shared or public host. It adds no
query of its own; like every panel
page it runs the shared frame's gate query and sidebar counts. The
transport adds no escaping, so a body containing a CRLF, `----`, CRLF
sequence reads as two messages. The transport also strips colons from
the To and Subject headers, so `Re: Hi` appears as `Re Hi`.

## Beyond `is_admin`

One boolean is all the panel checks. Finer-grained roles are app land:
add a `role` column and check it explicitly in your controllers. The
planned framework answer is per-model policy closures, plain PHP
closures, not a rules DSL, as a Phase 2; full RBAC only if real apps
demand it (see [`../design-decisions.md`](../design-decisions.md),
including the "what we will never build" context).

## What it deliberately doesn't do

No relations UI, no search, no schema editing, no bulk actions, each
omission is a design decision, not a backlog item. The panel edits
rows; it is not a schema designer. Schema changes stay in versioned
migrations ([chapter 5](05-database-and-migrations.md)). The SQL
browser below adds one more refusal: no free-text SQL in the panel.

## The read-only SQL browser

The same controller serves a second, strictly read-only section: a
table list, a schema view per table, and a paginated data view with a
column filter.

| URL | Method | What it does |
|---|---|---|
| `/admin/sql` | GET | browser home: table list with row counts |
| `/admin/schema/<table>` | GET | columns, types, defaults, the CREATE statement |
| `/admin/data/<table>` | GET | rows, 50 per page, newest rowid first, column filter |

Nothing on these pages can write, and that is not a promise kept by
careful SQL assembly. Every browser read runs on a **second database
handle** that SQLite itself opens read-only: the file is opened with
the `SQLITE_OPEN_READONLY` flag on a `mode=ro` URI DSN, so the engine
refuses writes no matter what statement reaches it. The browser needs
a file-backed SQLite `db.dsn`; on `sqlite::memory:` or another driver
its pages answer 501 with a message saying so, and the CRUD panel
above is unaffected.

The gate is the same: every browser action carries `#[Auth]` and
calls the same `deny()` guard, so a guest is redirected, a non-admin
gets 403, and an unknown table (or `sqlite_master`) is 404, exactly
like the CRUD routes. The `_migrations` ledger is hidden from the
browser's list (machinery, not content); `kip db` shows it, because
an operator debugging migrations wants it visible
([chapter 8](08-cli.md)).

The data view's filter is three server-validated inputs: a column
(one of the table's own columns from `PRAGMA table_info`, with
`password_hash` excluded), an operator (`=`, `!=`, `>`, `<`, `>=`,
`<=`, `LIKE`, `NOT LIKE`), and a value. The value is bound as a
parameter, so it always matches literally: `x' OR 1=1 --` is just a
string that matches no row. For `LIKE` you type the `%` yourself. An
empty value means no filter. `password_hash` is not offered as a
filter column because filtering on a hash would turn row visibility
into a hash-extraction oracle, and the hash never reaching the
browser is a contract this chapter states.

Why no free-text WHERE box: a free-form SQL expression can read any
column of any table through a subquery or a UNION, including
`password_hash`, which would break that same contract. The panel
gets a fixed filter; ad-hoc SQL belongs to `kip db` on the shell,
where the operator already owns the machine.

## Appearance and responsive layout

The panel ships three appearance modes. **Auto** (the default) follows the
operating system through `prefers-color-scheme`, which is pure CSS. **Light**
and **Dark** are submit buttons in a small POST form in the sidebar: they
target `POST /admin/theme`, which sets a `kip_theme` cookie
(`Path=/; SameSite=Lax; HttpOnly`, one year) and redirects back to the page that
posted. The site-root path is deliberate: one cookie carries one
preference across the panel and the app's public pages, so the two
surfaces cannot disagree. When the panel has no `kip_theme` cookie, a host
site's own `theme` cookie is honored as a fallback (`night` or `dark` reads as
dark; `paper`, `sepia` or `light` reads as light; `auto` or anything else
leaves the OS in charge), so a site that already lets visitors pick a theme
does not get an admin that ignores it. The panel's own choice always wins.
Colors are tokens that meet WCAG AA in both modes: text at 4.5:1, control
edges, the checkbox accent and focus outlines at 3:1. On phones every form
control and button is 44px tall and a table row too wide for the screen
scrolls inside its own container instead of the page. A cookie-bearing request is personal for the
page cache, which is correct, because a forced theme renders different
HTML. The next render puts `data-theme="light"` or `data-theme="dark"`
on `<html>`; with no cookie (or an unknown value, which reads as auto) the
attribute is absent and the media query decides. `auto` clears the cookie
with `Max-Age=0`, so cookieless, cacheable requests resume. The endpoint
validates both inputs: the theme must be one
of the three words, and the return path must start with `/admin`, so the
form cannot be aimed at another site.

Below 800px the sidebar becomes a 56px top bar. The table list, the theme
switcher, and the signed-in identity move into a menu that opens over the
page; the menu and the two filter panels (logs, data view) are native
`<details>` disclosures, closed or opened by the server (`open` renders
when a filter is active) and toggled by the user. The menu is pinned open
from 800px and the filter panels from 600px: `::details-content` support
is detected with `@supports` and the panel is shown with its summary
hidden; engines without it keep the summary as a working toggle, so the
panel is always reachable. Below 640px, data tables keep their real
`<table>` markup and
restyle into cards with `display:block`; each cell carries a `data-label`
attribute so CSS can show the column name next to the value. Tap targets
are at least 44px and form inputs render at 16px on small screens so iOS
Safari does not zoom.

The sidebar's per-table row counts now run on every admin page. That is
the same query pattern the tables home has always used (one catalog read,
one indexed COUNT per table), on an authenticated admin-only surface; the
one-query budget in [chapter 15](15-performance-contract.md) governs app
pages, and nothing in the panel is page-cached. On the SQL browser pages
the counts are sidebar chrome over the content database; the browser's
own data surface still reads only through the read-only handle. `deny()`
reuses its single gate query to also fetch the signed-in email, so the
identity line costs nothing extra.

## How it works

`App::__construct()` builds the router's namespace list: your
`controller_namespace` first, then `Kip\Admin\Controllers\` appended
only when `admin.enabled` is true and `db.dsn` exists. The app
namespace wins, so an app controller *can* shadow `/admin` by defining
its own `AdminController`. `Router::match()` maps `/admin/browse/posts`
to `AdminController::browse('posts')` by convention.

`AdminController` (`src/Admin/Controllers/AdminController.php`) builds
its own `View` rooted at `src/Admin/views`, not the app's container
`View`, whose root is your app's views directory. `Schema`
(`src/Admin/Schema.php`) is the only path schema metadata takes:
`tables()` queries `sqlite_master` once per request (memoized),
`columns()` runs `PRAGMA table_info`, and both assert the table is
known before SQL mentions it. `browse()` selects `rowid AS __rid, *`
ordered by rowid descending, `LIMIT 51`. The extra row is the
"next page" probe. Output goes through `View::e()` escaping.

`logs()` reuses the same guard and renders `src/Admin/views/logs.php`;
the window query lives on `RequestLog::page()` (`src/RequestLog.php`,
the logs schema's owner). It returns newest-first rows plus one probe
row, so the pager decides has-next and has-prev without a second SELECT,
and every dynamic value in the template goes through `View::e()`.

The SQL browser reads through `ReadOnlyConnection`
(`src/Admin/ReadOnlyConnection.php`) instead of the app's writable
handle. It percent-encodes the file path for the URI form first:
`#`, `%`, and `?` are legal filename bytes, and unencoded they would
change what SQLite opens (a `#` starts a URI fragment and silently
drops `mode=ro`). The `SQLITE_OPEN_READONLY` flag carries the
read-only guarantee even where URI parsing fails. No PRAGMA is issued
at open, because a journal pragma would throw on this handle.