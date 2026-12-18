# Agent instructions for this app

This app runs on Kip: plain PHP 8.3+, server-rendered, SQLite by default,
zero runtime dependencies. Read this file at the start of every session.
Kip's user guide is at https://github.com/Hyperion360/kip/tree/main/docs/guide.

## Commands

- `php bin/kip` lists every command.
- `php bin/kip serve` runs the dev server on localhost:8080.
- `php bin/kip migrate` applies pending migrations; `php bin/kip rollback` undoes the last batch. Rollback can drop tables and their data: use it in local development only, never against a database with real data.
- `php bin/kip make:migration <label> [--feature=<Name>]` creates a numbered migration in `app/migrations/`.
- `php bin/kip make:controller <Name>` creates a controller and its view.
- `php bin/kip make:feature <Name>` creates a feature folder with its own controller, view, migrations, and tests.
- `php bin/kip queue:work --once` runs one background job.
- `php bin/kip db "<SQL>"` runs a read-only query against the app database.

## Hard rules for this app

- Every page runs at most one query against the content database. Fold
  related data into that one statement with LEFT JOIN, correlated
  subselects, GROUP_CONCAT or json_group_array, or UNION ALL. Never add a
  second query to a page. The only exceptions are the audit write to the
  logs database and session validation on `#[Auth]` pages; see
  https://github.com/Hyperion360/kip/blob/main/docs/guide/15-performance-contract.md.
- Writes in one action happen inside one transaction
  (`$db->begin()` ... `$db->commit()`, and `$db->rollBack()` if anything throws).
- Every feature works with JavaScript turned off. Scripts may enhance a
  page, never be required to read, navigate, or submit.
- Bind every value: `$db->query('... WHERE id = ?', [$id])`. Never build SQL
  by concatenating input.
- Escape every value in a view with `$this->e($value)`.
- Mark every action a form submits `#[Post]`. `#[Put]` and `#[Delete]` are
  for JSON API endpoints only, because HTML forms cannot send them. Mark
  pages that need a signed-in user `#[Auth]`. A form on an `#[Auth]` route submits
  the token from `$session->csrfToken()` as `_token`. A guest form needs no
  token: the kernel checks same origin, so do not hand-roll a CSRF check
  (https://github.com/Hyperion360/kip/blob/main/docs/guide/06-security.md).
- Add no Composer runtime dependency without the owner's explicit yes.
- Never make a failing check pass by weakening it: do not add a second
  query to a page's budget test, skip or delete a test, or loosen an
  assertion to get a green run. Fix the code, or stop and report which
  check fails and why. Only the owner can approve a weaker check.

## Where things go

- Controllers: `app/src/Controllers/<Name>Controller.php`. The URL
  `/posts/show/7` calls `PostsController::show('7')`.
- Views: `app/views/<controller>/<action>.php`, layout in `app/views/layout.php`.
- Features: `app/Features/<Name>/`, created by `make:feature`, holds the
  controller, `views/`, `migrations/`, and `Tests/`.
- Migrations: `app/migrations/NNN_description.php`, never edited after they
  have run anywhere; add a new one instead.
- Configuration: `config.php`. Secrets come from the environment, never
  from a committed file.

## Testing

- Drive pages in-process with `Kip\Testing\TestClient`: it runs the full
  request cycle with CSRF and `#[Auth]`, no server needed. See
  https://github.com/Hyperion360/kip/blob/main/docs/guide/11-testing.md.
- Add one query-budget test per page shape, counting queries with
  `Database::onQuery`; assert the status first. See
  https://github.com/Hyperion360/kip/blob/main/docs/guide/15-performance-contract.md.
- A form that fails validation re-renders with status 422 and its errors;
  test both the 422 and the success redirect.
- Before calling work done, run the test suite (the skeleton ships no phpunit setup; see the phpunit.xml
  section of the testing chapter above) and load the changed pages
  in the dev server.
