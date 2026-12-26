# Changelog

## [Unreleased]

## [0.9.2] - 2026-12-26

### Changed
- `bin/release` ends by printing the rest of the release checklist with the version filled in: push the commit and tag, publish the GitHub release page from the full `CHANGELOG.md` section (the tag message stops at 2000 bytes) marked Latest, and confirm it in `gh release list`.

## [0.9.1] - 2026-12-24

### Fixed
- the non-ASCII words of a subject or extra header value are sent as RFC 2047 encoded words (UTF-8, base64, folded under 76 characters a line) instead of raw 8-bit bytes, with ASCII words and addresses left plain, and the dev mail preview decodes them; the log transport now records a non-ASCII subject in its encoded form.
- admin panel polish. A disabled pager link is drawn flat and dashed instead of as a live button; checkboxes draw a themed box, so an unchecked one no longer reads as disabled in dark mode (native in forced colors); filter controls and Apply share one 44px height; a command in help text no longer breaks mid-word; Edit and Delete sit further apart and get 44px targets on touch layouts; tables stay tables down to 640px (cards below that) and the filter panel stays open from 600px; the "No" chip fill is visible on a row; and a wide table scrolls inside its frame instead of widening the page.

## [0.9.0] - 2026-12-23

### Security
- the admin panel admits a user only when `users.is_admin` is exactly 1, so a stored `'1x'` or `1.9` (which PHP cast to 1) now gets 403 and every admin link and screen treats it as not an admin; a new migration, `011_check_users_is_admin.sql` in the skeleton and `012` in the blog, rebuilds the column with a CHECK so the database refuses any value but integer 0 or 1 while keeping exactly today's admins; an app made from an older skeleton copies that file into its own `app/migrations/` (chapter 12).

### Added
- `Mailer::send()` takes optional extra headers (such as `List-Unsubscribe`) and an HTML part, sent as `multipart/alternative` with the plain body first; `From`, `To`, `Cc`, `Bcc`, `Subject`, `Date`, `MIME-Version` and `Content-*` names are refused, and the dev mail preview shows an HTML message's plain part.

### Fixed
- on PHP 8.5 the S3 client, the OAuth providers and the build smoke test no longer print deprecation notices: they stop calling `curl_close()` (it has done nothing since PHP 8.0), and the smoke test reads the response status from the stream instead of `$http_response_header`.

## [0.8.1] - 2026-12-19

### Added
- a threat model page (docs/threat-model.md) that names the test behind each default defense, and composer check-docs now fails when a doc cites a test that no longer exists or links to a heading that does not exist

### Fixed
- the admin database editor no longer lists virtual tables, such as an FTS5 search index, or the tables SQLite keeps for them (`*_data`, `*_idx`, `*_content` and the like). Saving a row in one returned a 500 or corrupted the index, and later saves to the tables it covers then failed with "database disk image is malformed". The read-only SQL browser still shows them.
- dev-main now aliases 0.8.x-dev and the skeleton and blog apps require ^0.8@dev, so a constraint on the current minor resolves the development branch; the alias had stayed at 0.5.x-dev since 0.5.
- saving an admin row with a blank field no longer returns a 500 when the column is `NOT NULL` with a default. On create the column is left out of the INSERT so the default applies (DEFAULT VALUES when every field is blank). On update a blank column whose default is `''` writes `''`, and any other `NOT NULL` column is a 422 that names it, which the edit form now marks required.
- the admin create form now asks for the columns the database cannot fill itself. A text primary key or every column of a composite key (required, since SQLite would otherwise store a NULL key) and a `NOT NULL` `*_at` column without a default, such as `expires_at`, used to be hidden, so creating a row in those tables returned a 500 or stored a NULL key. An INTEGER PRIMARY KEY that is also a foreign key, such as `user_prefs.user_id`, is asked for too rather than invented by SQLite, and a key column with a default is optional. The plain INTEGER PRIMARY KEY id and `created_at` stay automatic, and the edit form is unchanged.
- an admin save that breaks a constraint the form cannot check (a duplicate UNIQUE value, a foreign key with no parent, a CHECK, or text sent to an INTEGER PRIMARY KEY) is now a 422 with SQLite's message, such as `UNIQUE constraint failed: settings.key`, instead of a 500.
- a failed admin save now re-renders the form inside the panel, with the error on top and the typed values kept (never a typed password), instead of a bare text page with no way back. The tab title starts "Not saved:", and a field the error names is marked, tied to the message and focused. The create form says what a blank field gets (the column default or an empty value), names the table a foreign-key field must match, and shows the ISO 8601 form for `*_at` fields. The edit form lists the row's set-once keys and timestamps, keeps a delete link on screens under 800px, and the create button reads "Create row".

## [0.8.0] - 2026-12-07

### Added
- `Kip\Validator` checks declared form fields against required, present (bool fields only: the key must be sent, true or false), int, number, bool, email, min, max, and in rules, returns one plain-English error per field for a 422 re-render, and returns only the declared fields as clean values. Number and bool fields accept JSON decimals and booleans, which other fields refuse.
- `Kip\Secret` wraps a password, token, or API key so dumps show [redacted], stack traces show only the class, string interpolation is an error, and JSON encoding or serialization throws. reveal() returns the plaintext.
- explicit pattern routes (`App::route()` and `Router::route()`) checked before convention matching, with parameters like `/blog/<slug>` and `/<slug>` and dotted literals like `/sitemap.xml`. Verb attributes, `#[Auth]` and CSRF apply unchanged, and the `'*'` rate-limit fallback now counts a POST to a dotted pattern route such as `/sitemap.xml`, which convention paths with dots never paid. Unmatched paths fall through to convention matching.
- `App::notFound(callable $handler)`, a hook for requests that match no route (including dotted or capitalised paths the convention grammar skips). The handler receives the Request and returns a Response or null for the standard 404, so an application can redirect legacy URLs. It runs after the rate limiter and never for a matched route or a 405, except the guest wrong-verb case the `guest_verb_mismatch_as_404` option answers as an unknown path.
- opt-in config key `guest_verb_mismatch_as_404`, which answers an anonymous request with an unsupported verb on an `#[Auth]` route with the same 404 as an unknown path (through the `App::notFound()` hook when registered). Default behaviour is unchanged.
- `Jobs::enqueue()` takes delaySeconds and maxAttempts. Retried jobs back off from 30 seconds to an hour, queue:work reports a rescheduled attempt as a retry, new apps get the columns in 008_create_jobs, and earlier apps keep today's exact queue behavior until they add the three columns.
- `Jobs::recoverStale(seconds)` puts a dead worker's running rows back to pending when they have attempts left and marks the rest failed, so a one-shot job never runs twice.
- `Database::query()`, `all()`, and `one()` expand a list parameter into one bound placeholder per item, so `WHERE id IN (?)` takes `[[1, 2, 3]]`. Positional and named parameters both work, and an empty list throws.
- in development, /admin/mail shows the log mail transport's newest messages with clickable links. It answers 404 outside env dev, under another transport, or when base_url is not a local host.
- skeleton/AGENTS.md gives every new app an agent contract covering commands, hard rules, file layout, and testing.

### Changed
- a jobs claim reads the next due row with two index seeks on a new (status, run_at, id) index, so 50,000 not-yet-due delayed jobs no longer cost each claim about 4 ms. 008_create_jobs creates the new index, chapter 14 shows the index swap for earlier apps, and the claim runs on SQLite, PostgreSQL 16, and MySQL 8.0. Due delayed jobs now run earliest run_at first, and immediate jobs stay first in, first out.
- upgrading an app created on 0.7.0 or earlier takes two manual steps for job delays and retries, since composer update touches neither file: add the jobs migration from guide chapter 14 (on MySQL, run_at and status are VARCHAR, because MySQL cannot index a TEXT column), and copy the new bin/kip from the skeleton, without which queue:work prints a rescheduled attempt as done.

### Fixed
- `Jobs::markDone()` and `markFailed()` write only a row that is still running, and runNext() fences its outcome on the attempt it claimed, so a late worker cannot overwrite a recovered or finished row.
- the admin panel and audit log now meet WCAG AA contrast in light and dark (control and button edges, placeholder text, the checkbox accent, visible focus outlines), no longer scroll the page sideways on phones, give form controls and buttons 44px phone targets, and follow a host site's `theme` cookie when the panel has no `kip_theme` choice of its own.

## [0.7.0] - 2026-11-24

### Added
- `Kip\Image` re-encodes untrusted rasters to WebP (pixel cap checked before decoding, longest-edge resize, JPEG orientation, PNG transparency), with `Image::available()` and `Image::isAnimated()`. ext-gd stays optional; `Kip\ImageException` reports undecodable images.
- guide chapter 17, the usability contract: pages answer the reader's questions by eye, context is inferred before it is asked for, interaction is a cost paid only when it buys something, and state is always visible.

### Changed
- the zero-JavaScript contract is now a progressive-enhancement policy: every framework feature still works with scripting disabled, and enhancement scripts are hand-written vanilla JavaScript with no libraries, no build step, no bundler, and no npm.

### Fixed
- Request::str() returns an empty string for an array value such as ?name[]=x instead of raising an "Array to string conversion" warning.

## [0.6.0] - 2026-10-26

### Added
- Auth::resume() establishes a session for a user the app already authenticated by its own policy, the seam app-owned OAuth gates call after their checks
- Discord, Facebook, and Apple sign-in with per-provider presets and a readiness gate: buttons render only while credentials pass a live probe (kip oauth:check), Apple authenticates with a per-request ES256 client-secret JWT and no signature-checked id_token is ever accepted from the front channel

## [0.5.1] - 2026-10-25

### Added
- the rate_limit config accepts a `'*'` fallback consulted when no explicit prefix matches; the hit still records under the request's own canonical prefix (per-surface buckets stay independent), explicit entries including `''` for POST / always win, the fallback counts only spellings the router's grammar admits judged on the whole path (first segment up to 64 bytes, no doubled or trailing slashes; grammatical spellings that route nowhere are still charged, one row per distinct segment within the prune grace), the fallback window joins the prune grace, and a fallback hit refuses an open transaction

### Fixed
- Backup re-hardens its modes on every run (0700 store directory, 0600 on both new and stale artifacts) and a chmod that fails now raises instead of quietly shipping a world-readable backup
- bin/release inserts the compiled section verbatim, so a fragment mentioning `$1` or `${2}` no longer vanishes as a regex backreference in the written changelog, and the one-line fragment refusal now catches a bare carriage return, which renders as a second line just like a newline

## [0.5.0] - 2026-10-04
0.5.0 is the first tagged release. The v0.4.0 tag TODOS.md staged behind gate G-A was never executed, and this round adds two capabilities (bounded `busy_timeout`, the View override directory), which are MINOR bumps per docs/versioning.md; during 0.x a minor may break, but no breaking change rides along here. This is also the last hand-assembled section: every release after it is `changelog.d/` fragments combined by `bin/release`, and the file's legacy headings are normalized to the bracketed dated form that script emits.
`Database` sets `PRAGMA busy_timeout = 5000` on every SQLite open: WAL lets readers proceed alongside one writer, but a second writer collides on the write lock, and a bounded 5-second wait turns intermittent write collisions into serialization, which is what multi-writer consumers (FPM workers plus a cron loop on the same files) need. The explicit pragma replaces PDO SQLite's implicit 60-second driver default with a stated contract. The two read-only opens that bypass `Database` (the admin panel's `ReadOnlyConnection` and the `make:migration` ledger read in `bin/kip`) set the same pragma; `busy_timeout` is per-connection state, so no write is involved.
`View` accepts a third constructor parameter, an override directory, wired from config key `views_override` (empty string when unset, so consumers that set none of the keys boot exactly as before). Templates and layouts resolve override-first, then the app root, then the feature root; a name the override directory lacks falls through untouched, and a miss names every root searched. The override winning is deliberate and diverges from controller resolution on purpose: presentation is what a skin exists to replace. Scope: app views and layouts only; the admin panel and the `kip make:` scaffolds render framework-shipped views through their own View instances and are not skinnable. The page cache sits above View, so switching or editing an override is a purge the app owns (`kip cache:clear`). Guide chapter 4 documents the resolution order and the scope.
`bin/release <x.y.z>` combines `changelog.d/` fragments into a dated Keep a Changelog section, commits, and writes an annotated tag; pushing stays a separate, explicit step. It merges a seeded Unreleased body into the release section instead of stranding it, checks each git step before the next (a failed add never cascades into a commit or tag), and embeds the compiled notes in the annotated tag so `git show vN` is self-contained; those failure guards and the `views_override` null degradation are pinned in the test suite. Changes land with a one-line fragment (type one of Added, Changed, Fixed, Security, Deprecated, Removed) instead of a hand-edited CHANGELOG, so parallel branches never touch the same changelog line. CONTRIBUTING documents the flow; the fragments that shipped with it are consumed by this section.

## [0.4.0] - 2026-09-29
`Response` header values may now be a flat list of strings beside the single string (two `Set-Cookie` fields on one response is the first consumer): the constructor and `withHeader()` accept the list shape and still refuse nested arrays, non-string leaves, and CR/LF in any leaf at construction, where the rejection belongs; the new `withAddedHeader()` appends one value under the same name, an existing scalar becoming the list's first leaf; `send()` emits list leaves with `header()` in append mode so every leaf reaches the client; the page cache stores headers as JSON, which roundtrips lists unchanged, its X-Robots-Tag/Vary/ETag scans decide per leaf (a list ETag keeps its first leaf), and the Set-Cookie cache refusal was already name-based and stays that way; `TestClient`'s cookie jar absorbs every leaf of a list-valued Set-Cookie.
`Kip\Theme` extracts the theme-cookie mechanics the admin panel and the blog example each carried twice: `current()` returns the whitelisted cookie value or null when the cookie is absent or garbage (the word list is policy, callers pass their own, so an app with reading themes like paper/sepia/night reuses it unchanged), and `cookie()`/`clearCookie()` build the exact `Set-Cookie` wire values both apps emit (`Path=/`, one-year `Max-Age` for a choice, empty value with `Max-Age=0` for auto). The admin theme endpoint, the admin frame's theme read, and the blog's `Nav` read plus `ThemeController` write now go through it; every emitted byte and every fallback is unchanged.
`Kip\Redirects::safeReturn()` extracts the same-site return-path validator that three controllers enforced by hand (the admin theme endpoint, the blog's public theme endpoint, and Kiption's app-side copy): leading slash, no protocol-relative spelling, no CR/LF/NUL, no backslash, no dot segments, query strings and fragments preserved, anything else falls back to a caller-supplied path. The admin endpoint keeps its own `/admin` prefix rule and the blog keeps its GET-route whitelist on top; only the generic checks moved, and the dot-segment rule now also ends a `..` segment at a fragment marker, one spelling stricter than before. Theme-switch behavior is otherwise unchanged.The admin panel ships a full visual redesign of its nine views: a warm,
square-cornered design system on CSS custom properties, light and dark
themes without JavaScript (a `kip_theme` cookie set by a new
`POST /admin/theme`, which validates the theme word and the return path),
and a responsive sub-800px layout where the sidebar becomes a top bar,
menus and filters open through CSS only, and data tables restyle into
labeled cards. Routes, guard model, and field conventions are unchanged.
The blog example wears the new design: serif reading layout, light/dark
themes with a public `POST /theme` endpoint, and a footer Auto/Light/Dark
switch on every page.
kip openapi resolves controller source directories through the app composer.json psr-4 mapping (the make: resolver), refusing unmapped or ambiguous namespaces instead of scanning a hardcoded app/src; without a composer.json the documented convention applies.
New `kip cache:clear` deletes the file-backed page cache and its WAL sidecars, and the deployment chapter adds the matching rule: clear on every deploy, because a page cached while public stays servable until its TTL even after auth is added to its route.
`kip build` assembles, compiles, and smoke-verifies a single-file server artifact of the app, manually and locally: the prepare step stages a copy with `composer install --no-dev`, rewrites path repositories to absolute materialized copies, prunes tests/docs/.git from vendor, and ends with a shipped-inventory assertion that refuses a partial artifact by name (app/Features missing means feature migrations would be silently skipped while migrate reports success); the compile step is a native script on Linux with no Docker, and the official builder image through a feature-detected Docker daemon elsewhere (no daemon: both alternatives printed, exit 1, nothing built); the smoke step boots the artifact on a port from 8093 up, requires 200 from a known route, and runs migrate through the artifact against a scratch data directory. Nothing automatic ever invokes it and no app needs it to deploy.
The two shipped apps' `config.php` read `KIP_DATA_DIR` to point the three SQLite databases (and the mail log) at one writable directory outside the app; unset, every default path is unchanged. The variable is what an embedded, read-only artifact needs at runtime.
Both shipped apps declare `ext-pdo_sqlite` in their `composer.json` require: the single-file builder compiles exactly the PHP extensions the embedded app declares, so the SQLite driver every Kip app actually uses at runtime must be stated there or the artifact cannot open its databases (found by the first real build).
Guide chapter 10 documents the standalone-server deployment shapes (the prebuilt server plus a prepared app directory under systemd, and the optional `kip build` single-file artifact) and chapter 1 documents `KIP_DATA_DIR`.
`bin/kip` gains `schedule`: `app/schedule.php` maps cron expressions to kip command strings, callables, or lists of those; plain `kip schedule` lists every entry with its next due time and exits 1 on any invalid entry, so it doubles as a deploy-time sanity check, and `kip schedule --due` runs the entries matching the current minute for the crontab line `* * * * * cd /app && php bin/kip schedule --due`.
The scheduler is silent on a clean run (job output passes through, an absent schedule file is completely silent), one failing entry never stops the others, and the run exits non-zero when any due entry failed; a scheduled command's first token is validated against bin/kip's own command list, so a typo reports instead of silently "succeeding".
The five-field expression subset (star, number, ascending range, step on a star or range, comma lists; 0 and 7 both Sunday) follows the cron day-field rule exactly: both day fields restricted means either matches, a day field starting with a star (plain or stepped) means both must; day and month names, bare-number steps, and descending ranges are rejected with an error naming the field, and expressions evaluate in PHP's default timezone.
`kip schedule --due` holds a flock on `app/schedule.lock`: an overlapping invocation prints one line and exits 0 (cron mails it), the kernel releases the lock when the holder dies so a crashed run never blocks the next one, and a command job keeps the lock until it exits if the scheduler is killed mid-run.
Configured fixed-window rate limiting ships as a battery: a `rate_limit` config maps a URL prefix (the first segment, canonicalized through the router's separator rule so dashed and underscored spellings share a bucket, `''` for `POST /`) to a `max`/`window` pair, the kernel counts every non-GET/HEAD request to a configured prefix before routing (one upsert; page renders and unconfigured apps issue zero limiter queries), and answers over-limit requests 429 with `Retry-After`. The `rate_limits` table ships as migration 009 in both bundled apps with `window_start` a unix integer so the retiring DELETE seeks its index; SQLite 3.35+ or PostgreSQL 9.5+ is checked at boot, and a counted request never joins an open transaction (the Jobs::claim contract).
Equivalent IPv6 spellings share one rate-limit bucket; an address-less request shares one bucket per prefix, the safe direction.
The page cache's table extractor no longer reads `ON CONFLICT ... DO UPDATE SET` as a write to a table named `set`, so app upserts keep purging exactly the tables they write, and the limiter's counter writes never purge cached pages.
`Database::serverVersion()` reports the version PDO cached at connect, for boot-time capability checks without a query.The `#[Json]` route attribute (on a method or a controller class) makes the kernel wrap the action's non-`Response` return value as `application/json`, encoded with `JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES`; a `Response` return passes through untouched.
`Request` carries the raw request body and a `json()` parser (an array for object and array documents, null for an empty, malformed, invalid-UTF-8, or scalar body); `TestClient::request()` accepts a body and a new `postJson()` posts JSON payloads.
Non-GET requests may present the CSRF token in an `X-Csrf-Token` request header, equivalent to the `_token` POST field.
A `#[Json]` route whose non-GET body claims a JSON media type but does not parse is answered 400 before the action runs; the guard sits after the CSRF gate, so a tokenless request stays 403.
A GET carrying a body is neither served from nor stored in the page cache.
`Kip\Webhook::verify()` checks signed webhooks: HMAC-SHA256 over the raw body, constant-time comparison, bare hex and `sha256=` prefixed signatures.
`kip openapi [file]` emits an OpenAPI 3.1.0 document from the app's routing conventions (verb attributes, `#[Auth]`, `#[Json]`, required parameters), with zero new dependencies.
bin/kip gains three create-only generators: make:feature (the chapter 3 feature-folder shape: controller, index template, empty migrations dir with a dotfile .gitkeep the ledger skips, Tests stub), make:controller (layered controller plus its view template, placed by the app's composer psr-4 mapping), and make:migration (next-numbered across the whole migration ledger, feature-targeted by flag or working directory, refusing a name the database already applied); every collision is a named refusal with exit 1 before anything is written.Response construction refuses header values that are not strings or that contain CR/LF, with a clear exception at the boundary; previously a malformed value survived until send time (or was silently skipped when the page cache stored it).
A session user id that is not integer-shaped (a fractional string like '1.5', an array) is audited as a guest instead of being truncated to an integer.
The Migrator unwinds nested savepoints a failed migration left open, so a migration that opens a transaction and throws can no longer leak transaction depth past the failure.
The audit-log retention prune seeks the new requests(julianday(created_at)) expression index instead of scanning; the DELETE statement itself is unchanged.
An app ETag spelled in any letter case leaves the framework as one ETag field; the conditional-GET canonicalization used to append its own spelling beside the app's, sending two validators (RFC 9110 §8.8.3 allows one).
Backup snapshots bind the `VACUUM INTO` target path as a parameter instead of a hand-quoted SQL literal.
bin/kip reports the underlying OS reason when a Features directory cannot be listed (the Migrator idiom).
The admin panel gains a read-only audit-log viewer at `/admin/logs`: newest-first rows from the `log_db` database with method, status-class, path-prefix, and user filters, cursor-based pagination, and exactly one SELECT per view; it adds no indexes to the audit tables, and an app without `log_db` configured gets a 403 naming the key instead.
Durable background jobs ship as a battery: `Kip\Jobs` enqueue joins the caller's transaction (a rolled-back request rolls its jobs back too), `kip queue:work --once` claims and runs one job for cron with exit codes cron can read, the loop form drains continuously, two workers can never claim the same row, a failed row keeps its error and is never retried automatically, and a done row clears its payload. The `jobs` table arrives as migration 008 in both shipped apps; guide ch. 8 documents the command and ch. 14 the mail pattern.
The admin panel gains a read-only SQL browser: /admin/sql lists tables with row counts, /admin/schema/<table> shows the columns and the CREATE statement, /admin/data/<table> pages through rows with a column filter. Every browser read runs on a second database handle SQLite opens read-only (SQLITE_OPEN_READONLY on a mode=ro URI DSN, with the file path percent-encoded), so no statement it issues can write; the filter offers only the table's own columns (password_hash excluded) and a fixed operator set, with the value bound as a parameter.
kip db runs a single read-only SELECT or PRAGMA against the app database through the same read-only handle and prints tab-separated rows; with no query it lists the tables, migration ledger included. Values print control bytes escaped, NULL prints as NULL, and anything other than SELECT or PRAGMA, a query error, or a missing database file exits 1 without ever creating the file.
"Sign in with" Google, GitHub, and Microsoft ships as one config-driven client, `Kip\Auth\OAuthProvider`: authorization-code flow with session-bound single-use state, PKCE S256 where the provider supports it (on by default for a custom provider, an explicit `pkce => false` opts out), redirect URIs pinned from config at both ends of the flow, redirect-refusing transports, and principal-bound flows that a logout forgets. The access token never reaches the session, an exception message, or a log line.
OAuth identities link through the new `oauth_identities` table (skeleton migration 009, `user_id REFERENCES users(id) ON DELETE CASCADE`): `Auth::linkOAuthIdentity()` attaches one and never transfers ownership, `Auth::loginOrRegisterOAuth()` turns the login-or-register policy where the identity row is the only login key, a provider email never resolves to an existing local account, and only a provider-VERIFIED, locally-unused email may seed a fresh account with an unusable random password. A password reset severs the account's linked identities; an app without the table resets exactly as before.
The skeleton wires the routes: /oauth/start/{provider} and /oauth/callback/{provider} (an unknown or unconfigured provider is a 404), a signed-in start links the identity to that account, every failure redirects to /auth/login?oauth=failed|refused with an enum-only flag, and every OAuth response carries Referrer-Policy: no-referrer and Cache-Control: no-store. Provider secrets come from KIP_OAUTH_{GOOGLE,GITHUB,MICROSOFT}_CLIENT_ID/_CLIENT_SECRET and a provider appears on the login page once both are set; guide ch. 6 documents the config, the policy table, and the Microsoft note (its user-info carries no verification marker, so it can attach to an account but never create one).
- Cache-format versioning and consolidation hardening. Stored cache rows carry
  a format version; when the rules that decide what may be stored change, the
  tables clear once on first open, so rows written under older rules never
  outlive them. Responses carrying `Vary` are not stored (the cache key is path
  plus query; a declared variance that key cannot model is not shared). A
  deferred task that opens a transaction and fails is unwound to its entry
  depth, and deferred database writes purge cached pages like in-request
  writes. A malformed stored CSRF token fails closed (invalid, not an error)
  and `csrfToken()` replaces it. Conditional GET compares weakly on both sides
  (a `W/` response tag matches a plain member), honors an app ETag spelled in
  any letter case, parses `If-None-Match` lists respecting quoted commas, and
  a 304 carries `Content-Location` alongside the cache-relevant headers.
- Review batch, external pass. Requests carrying an `Authorization` header
  are never served from or stored in the page cache (RFC 9111 shared-cache
  rule). An ETag an app sets on a response is kept through the cache
  roundtrip instead of being replaced by the body hash on HIT. A 304 now
  carries the 200's `Cache-Control`, `Expires` and `Vary` when present
  (RFC 9110), and `If-None-Match` accepts comma lists and the `*` wildcard.
  A controller that opens a transaction and then fails no longer leaks it
  into the next request on a persistent App. `runDeferred()` closes the
  session even with an empty queue. `begin()` reconciles its depth after a
  driver-side implicit commit. `bin/kip` covers autoload and config loading
  under the same `kip:` failure contract. Config integers accept ints and
  numeric strings and fail loudly otherwise, naming the key. The dev error
  page substitutes invalid UTF-8 instead of erasing the message. CI runs
  PHP 8.3, 8.4 and 8.5.
- A `.csv` upload whose content libmagic reports as plain text is accepted.
  libmagic's CSV rule varies across PHP builds (the same two-line CSV came
  back `text/csv` on 8.4 and `text/plain` on 8.3 in CI), so the strict
  single-MIME equality rejected legitimate CSV uploads on some servers.
  Text-family extensions accept the plain-text verdict; binary formats keep
  the strict single-MIME check.
- The dev-mode error page is a real page: a self-contained HTML document
  with the exception, where it was thrown, the request that triggered it, and
  the stack trace, styled by one inline stylesheet (no external requests, no
  scripting, every dynamic value escaped). It used to be a bare heading and
  an unstyled pre block. Production responses are unchanged: the generic
  message, full detail to the log.
- Every autoloaded file under `src/` now declares `strict_types=1`, so a
  scalar type mismatch inside the framework is a `TypeError` instead of a
  silent conversion; until now the runtime relaxed exactly what the level 6
  analysis gate forbids. Almost no working app changes behavior: the places
  where app-authored data reaches a typed framework parameter coerce
  deliberately first, so a config integer written as a string (`'30'`) and
  a session `user_id` stored as `'7'` keep working. A session `user_id` that is not numeric is audited as a
  guest. Two exotic corners do tighten: a non-string value where a
  string-typed config key belongs (an integer DSN) now throws at
  construction instead of being coerced, and an autowired class whose
  scalar constructor default is bound to a mistyped constant (a string
  constant defaulting an int parameter) now throws where reflection used
  to coerce. The one file without the declaration is
  `src/Routing/RouteMatch.php`, on purpose: `invoke()` is where the
  framework calls application code with strings parsed from the URL, so an
  app action declaring an `int` parameter keeps receiving a coerced value.
  A test pins both the declaration and that exemption.
- Added `SECURITY.md` (private disclosure via GitHub's vulnerability
  reporting, scope, and what a good report includes) and `CONTRIBUTING.md`
  (the quality gate as the first line: `composer check`, what it enforces,
  and the docs-change-with-code rule). README and the getting-started
  chapter now state plainly that Windows is untested and WSL is the
  supported path there.
- The docs fidelity check validates every digit file-count claim in the doc
  set ("<N> files", "N-file"), not only the one in `docs/guide/README.md`;
  the versioning page's core-size claim was wrong once (it said 19 when
  src/ held 31) and nothing caught it. Both live claims are defined to mean
  the same thing, every PHP file under `src/`. Incidental digit mentions
  that are not src/ claims (one exists, a static-analysis example in the
  testing chapter) sit in a written exceptions ledger whose entries fail as
  stale once the sentence they excuse changes. Word-number claims
  ("thirty-five files") are still checked in the guide README only, where
  prose cannot trip them.
- `bin/kip` reports failures instead of printing a stack trace. The CLI was
  autoload, config, then a bare `match`, so a framework exception (a failed
  database open on `kip migrate`, the new unreadable-migrations-directory
  error) exited 255 with a trace on stdout. It now prints
  `kip: <exception>: <message>` to STDERR and exits 1, the same code the
  argument-validation arms already use. One failure code, deliberately: a
  deploy script branches on zero versus non-zero. `skeleton/bin/kip` and
  `examples/blog/bin/kip` are byte-identical and a test now enforces it.
- The page cache refuses to store a response carrying
  `X-Robots-Tag: noindex` (comma lists such as `noindex, nofollow`
  included). Pages that opt out of indexing are exactly the junk-URL shapes
  that would otherwise each consume a TTL-bounded cache row; the refusal
  mirrors the file-cache layer in apps built on the skeleton. Other robots
  directives (such as `noarchive`) still cache.
- `Database` transactions nest. A `begin()` inside an already-open
  transaction opens a SAVEPOINT instead of throwing "There is already
  an active transaction"; the matching `commit()` releases it and `rollBack()`
  undoes only that level's work. `Auth::createReset()` and
  `Auth::resetPassword()` therefore work inside a caller's transaction (both
  used to fail there), and the same is now true for the page cache's write
  transaction and every migration. Unmatched `rollBack()` is still a no-op
  and an unmatched `commit()` still errors, as before. The savepoint
  statements do not fire the `onQuery` tap, so query-budget tests and cache
  tagging see no new statements.
- **Behavior change: non-canonical URL spellings now 404 instead of serving
  the page.** A trailing slash (`/posts/`, `/posts/show/1/`) was silently
  trimmed, `/home` served the root page's controller, `/posts/index` served
  `/posts`, and `//browse` served the home page (a `parse_url` quirk that
  read the path as a host). Each is now a plain 404, matching how uppercase
  and double-slash paths already behaved: one canonical URL per page. Link
  to the home page as `/` and to index actions at the bare controller path.
  Redirecting instead was considered and rejected: a 301 on a POST turns the
  redirect into a GET in old clients, and the router's design is strict
  canonicalization, not repair.
- Cached pages no longer fossilize the framework's default response headers.
  `PageCache::put()` stored the full header array, defaults included, and a
  cache HIT replayed the stored values over the current ones, so a tightened
  default (a stricter CSP, say) did not reach already-cached pages until the
  TTL expired them. Defaults are now stripped before storing and re-derived
  from the running framework on every HIT; headers an app set itself are
  still cached and replayed. Rows written by an earlier version keep their
  fossilized headers until the TTL expires them; no schema migration, the
  cache self-heals inside one TTL. `Response::defaultHeaders()` exposes the
  current defaults (new public static method).
- Route attributes are autoloadable: `Get`, `Post`, `Put`, `Delete` and
  `Auth` each live in their own file under `src/Routing/`. They were
  declared together in `Attributes.php`, which PSR-4 could not resolve,
  so `class_exists()` was false for all five. The router never noticed
  because it compares attribute names as strings, but apps and tooling
  analyzing their own controllers saw every `#[Auth]` as an unknown
  attribute. `Attributes.php` is gone; it was never public API, and code
  that names `Kip\Routing\Auth` and friends keeps working unchanged.
- **Security, behavior change: `#[Auth]` now gates every spelling of it.**
  The router used to require the exact name `Kip\Routing\Auth`, so an
  `#[Auth]` the controller never imported (which PHP resolves to the
  controller's own namespace), a global `#[\Auth]`, or a different letter
  case such as `#[auth]` was silently ignored and the route served guests.
  The router now matches the short name case-insensitively. `#[Auth]` on a
  controller class, a base class it extends, an interface it implements, or
  a trait it uses requires login for every action in it, and a method-level
  `#[Auth]` on a parent's, interface's or trait's declaration of an action
  still gates an override that leaves it off. An app attribute of its own named `Auth`, `Get`,
  `Post`, `Put` or `Delete` is now read as Kip's. A route that was public only because of one of
  those spellings now redirects guests to `/auth/login`. If you wrote `#[Auth]` in any of those forms, those routes
  were reachable without login before this release; check your request logs
  for them. Verb attributes get the same case-insensitive match: a method
  marked `#[post]` used to be treated as unmarked and served GET, and now
  answers POST only, so a GET to it returns 405.
- **Security: login timing no longer reveals which emails are registered.**
  A failed login for an unknown email now runs a discarded
  `password_hash($password, PASSWORD_DEFAULT)`, the same algorithm and cost
  `register()` uses on whatever PHP is running. It used to verify against a
  fixed cost-10 hash, so on PHP 8.4 (default cost 12) an unknown email
  answered about four times faster than a real account (52ms against
  208ms). An account whose stored hash PHP does not recognize (empty or
  corrupt) now takes the same path; `password_verify()` used to reject it
  in microseconds, exposing it. Measured on 8.4, all three failure paths
  take 211 to 214ms. A bcrypt hash with a malformed salt or cost counts as
  unrecognized too, while valid `$2a$`, `$2b$` and `$2x$` hashes still log
  in. A password containing a NUL byte fails the same way, and just as
  slowly, for known and unknown emails. A valid hash stored at another cost or algorithm (every account
  after a PHP 8.3 to 8.4 upgrade, or rows imported from another system)
  verifies at its own speed, so a successful login now rewrites any hash
  `password_needs_rehash()` flags at `PASSWORD_DEFAULT`. Limit: such an
  account stays distinguishable by timing until its owner next logs in.
  The rewrite changes the session epoch, so that login ends the user's
  other sessions, once. The write only applies if the stored hash is still
  the one just verified, so a password reset that lands in between wins,
  while two simultaneous logins with the same password both stay logged
  in. Two kinds of hash keep their outdated form: an argon2 (or other
  non-bcrypt) hash of a password over 72 bytes, which bcrypt would
  truncate, and any hash of a password containing a NUL byte.
- **Security, behavior change: verb attributes follow the class hierarchy.**
  The router read `#[Get]`, `#[Post]`, `#[Put]` and `#[Delete]` only from
  the method it resolved, so a subclass overriding a parent's
  `#[Post] store()` without repeating the attribute made `store()` GET-only.
  CSRF is enforced only on non-GET requests, so that action became reachable
  by a cross-site GET. An action now takes its verbs from the nearest
  declaration that names any (the method itself, then its class's traits,
  then each parent and its traits, then interfaces). An override that
  declares its own verb still wins. If an override of yours relied on
  dropping the parent's verb to answer GET, add `#[Get]` to it.
- A new password containing a NUL byte is refused as bad input instead of
  failing with a 500: the skeleton's password-reset form and the admin
  panel's user editor answer 422 with a form error, and `kip user:create`
  exits 1 with a message. `password_hash()` throws on a NUL byte, and none
  of the three checked for one first.
- `Container::make()` detects a circular constructor dependency and throws
  a `RuntimeException` naming the loop (`A -> B -> A`). It used to recurse
  until PHP ran out of stack or memory, a fatal error with no hint of which
  classes were involved.
- **Behavior change: one URL per controller.** The router studly-cased the
  controller segment and then looked the class up with `class_exists()`,
  which ignores case, and treated every `-` or `_` as a word break even at
  the edges. `/posts-`, `/_posts`, `/po--sts`, `/po-sts` and `/post-s` all
  reached `PostsController`, and so did
  `/secretform` for `SecretFormController`. A controller segment that
  starts, ends or doubles a separator now 404s, and the studly name must
  equal the declared class name exactly. Link to `SecretFormController` as
  `/secret-form`. Whether the case-insensitive form worked before depended
  on the filesystem (it did on macOS, and on Linux only when the class was
  already loaded), so production links were unlikely to rely on it.
- New migrations, skeleton `007_index_login_attempts_by_time` and blog
  `006_index_login_attempts_by_time`: the login throttle's checks and prunes
  read the whole `login_attempts` table on every login, because the
  existing index could not serve `(email = ? OR ip = ?)` or a comparison on
  `julianday(attempted_at)`. The migration replaces
  `idx_login_attempts_lookup` with expression indexes on
  `(email, julianday(attempted_at))`, `(ip, julianday(attempted_at))` and
  `julianday(attempted_at)`, and every throttle query now plans as an index
  SEARCH. Apps derived from the skeleton should copy it; no framework code
  changed. Needs SQLite 3.20 or later.
- The tutorial blog meets the one-query page budget of guide chapter 15.
  `PostsController::show()` ran two queries, the post and then its
  comments; it now folds the comments into the post's row with
  `json_group_array()`. The post listing sorted every post to return one
  page; blog migration `007_add_posts_created_at_index` lets it read
  through an index instead. The tutorial's Step 6 and Step 7 teach both,
  and a test renders each page against the blog's migrations and fails on
  a second query. It decodes the comment JSON with
  `JSON_INVALID_UTF8_SUBSTITUTE`, so one comment posted with invalid UTF-8
  cannot make the post's page fail. The JSON functions are built into
  SQLite 3.38 and later; older builds need the JSON1 extension.
- **Security: the admin panel no longer exposes password hashes.** The
  browse table masked the `password_hash` cell as `••••` but still wrote the
  full hash into that cell's `title` attribute, so it was in the page source
  and in the hover tooltip. The title is now masked the same way. Present
  since v0.3.0.
- **Security: password-reset timing no longer reveals which emails are
  registered.** The skeleton's `remind()` sent the reset email inside the
  request, and only for existing accounts, so a known email answered
  slower (5.0s against 0.02s against a stalled SMTP relay, and roughly
  100 to 500ms against a healthy one). New `App::defer(callable)` queues
  work that `App::runDeferred()` runs after the response is sent; the
  skeleton's front controller calls `fastcgi_finish_request()` first, so
  under PHP-FPM the client never waits on it. `remind()` now defers the
  send. Apps built from the skeleton should copy both the `remind()`
  change and the three lines added to `public/index.php`; without them
  the queued work still runs, at script shutdown, rather than being lost.
  `runDeferred()` closes the session before running the queue, so a slow
  send never holds the visitor's session lock (which would stall their next
  request only for an existing account). `TestClient` runs deferred work
  after each request, as production does.
- The page cache caps its row count. Every distinct query string got its
  own row with no limit, so requests like `/posts?junk=N` grew
  `cache.sqlite` until the TTL pruned them (60 requests added 60 rows in a
  local probe). New `cache_db.max_pages` (default 10000) evicts the oldest
  pages once the table is full, in two set-based statements, so a cache
  already far over the cap is trimmed in one request instead of a statement
  per row. An index on `created_at` serves both that eviction and the TTL
  prune, a new index on `page_tags(key)` lets every delete by page (prune,
  eviction and purge, which all scanned the tag table before) find its
  rows directly, and each `put()` now runs in one transaction. A `max_pages` below
  1 is refused, since it would evict every page as it is written.
- A guest gets the login redirect on an `#[Auth]` route whatever the
  request: the wrong verb used to answer 405 with an `Allow` header, and a
  POST without a CSRF token answered 403, and both confirmed to a guest
  that the route existed. The login gate now runs before the CSRF check,
  reversing the documented order. Logged-in users still get the 405 and
  the 403. `MethodNotAllowedException` gains a `requiresAuth` property
  (constructor default `false`, so existing code keeps working).
- Two more default response headers: `Referrer-Policy:
  strict-origin-when-cross-origin` (pinned, so a token-carrying URL such as
  `/auth/reset/...` never reaches another site in a `Referer`) and a
  minimal `Content-Security-Policy: base-uri 'self'; object-src 'none'`.
  The CSP sets no `script-src` and no `frame-ancestors`, so it blocks
  nothing Kip pages do; pass your own header to replace it.
  `Strict-Transport-Security` stays a deployment choice (guide chapter 10).
- `SessionStarter` enables `session.use_strict_mode`, so PHP replaces a
  session id it never issued instead of adopting one planted in the
  cookie. PHP's default is off. Login already regenerated the id, so this
  closes the guest-side half.
- Two declared return types made true: `Database::lastInsertId()` casts
  PDO's `string|false`, and `View::render()` casts `ob_get_clean()`'s
  `string|false`. Both previously relied on coercive mode to turn a
  `false` into `""`.
- `Migrator` lists migrations with `scandir()` instead of `glob()`, and
  refuses a directory it cannot read. `glob()` returned an empty list for an
  unreadable directory, a path that is a file, and a path containing a glob
  character such as `[`, so `migrate` reported success without applying
  anything. A migrations path that exists but is not a readable directory now throws a
  `RuntimeException` naming the path and what to check. A path that does
  not exist at all is still a no-op, as before; a dangling symlink in its
  place throws. Dotfiles in the directory
  are skipped. An entry named like a migration that is not a regular file
  (a directory, or a symlink whose target is gone) also throws, naming the
  entry, instead of dropping out of the batch.
- `Container::make()` is generic over the class it is given, so callers
  and downstream apps get the requested class back instead of `object`.
  The public signature is unchanged.
- Array value types on every framework array surface, so apps running a
  static analyzer see real shapes rather than bare `array`. Key types follow
  what PHP and PDO actually produce: `array<array-key, mixed>` for
  superglobal-shaped maps and database rows, because `?0=x` yields an
  integer key and `SELECT 1 AS "0"` yields one in an associative row.
  Your app's runtime behavior does not change: these are docblocks, and PHP
  does not enforce them. If you run a static analyzer against your own app,
  expect new findings where you were passing something looser than the
  documented shape, because the shape is now written down. The three most
  likely: a non-string value in the `$headers` array you hand
  `new Response(...)` (now `array<string, string>`), a non-sequential array
  of table names passed to `PageCache::put()` (now `list<string>`), and a
  widened check such as `instanceof` on the result of
  `$container->make(Foo::class)`, which the analyzer now knows is a `Foo`.
  Each is a one-line fix in your code or a local `ignoreErrors` entry; none
  of them is a runtime break.
- Dev-only static analysis: `composer lint` runs PHPStan at level 6 over
  `src/`, and `composer check` runs lint, the docs check, and the test
  suite in order. The scripts call PHP through Composer's `@php`, so they
  use the same PHP binary as Composer regardless of `PATH`. Nothing is
  added to the runtime `require`, which stays `php >= 8.3` and `ext-pdo`.
- The distributed package no longer ships `scripts/` or
  `phpstan.neon.dist`; both are repository tooling.
- Session revocation on password change: sessions carry a password epoch
  (hash prefix) checked by the kernel's `#[Auth]` gate, a password
  reset or admin password edit revokes every previously logged-in
  session. Fail-closed for missing tables/rows/legacy sessions.
- Split throttle buckets: with the `login_attempts.kind` column
  (skeleton migration 006), password-reset requests count against their
  own limits (3/account, 10/IP per 15 min) instead of the login counter;
  apps without the column keep the shared-counter behavior.
- Review hardening batch: atomic
  batch rollback in the Migrator, backup zip finalization checks +
  14-day archive retention, upload hard-denylist + authoritative
  on-disk size check, mailer log-write check + STARTTLS peer pinning +
  5s timeouts, enumeration-safe `remind()` under mailer failure,
  transactional+timing-equalized `createReset()`, shared constants for
  the ledger table / max-bytes default / redaction regex, migration 005
  (unique token index), pre-marker SQL rejection in `.sql` migrations.
- Test-gap closure: the SMTP transport is now covered by a scripted fake
  server (full conversation, AUTH LOGIN, dot-stuffing, STARTTLS/connection
  failures), `Response::send()` runs under process isolation, and the
  `bin/kip` DB-touching arms (migrate/rollback/user:create/backup/logs)
  are exercised end to end against a throwaway app with a hand-rolled
  autoloader. Line coverage 91.4% → 96.7%; the only uncovered lines left
  need a real SAPI, sendmail, or a missing ZipArchive extension.
- Packaging split: the repository now holds three separate units.
  `kip/framework` (root: `src/` + `tests/`, tests self-contained via
  `tests/Fixtures/`), `kip/skeleton` (`skeleton/`, a minimal app template
  with the auth battery pre-wired and no demo content), and
  `kip/example-blog` (`examples/blog/`, the complete blog app, the
  tutorial's end state). Root `composer.json` no longer autoloads `App\`.
  that mapping now lives in `skeleton/composer.json` and
  `examples/blog/composer.json`, each resolving `kip/framework` via a local
  path repository until it's published to Packagist.
- Named authorization policies: `App::policy(name, closure)` registers a
  plain PHP closure per name (once per App; a duplicate name is an
  error), and `#[Auth(policy: 'name')]` runs it after login validation
  and CSRF and before the controller, passing the request's `Session`
  and `Request` in that order (a closure may declare only the
  `Session`). `false` is the framework's plain 403 `Forbidden`, on
  `#[Json]` routes too, while a guest still gets the login redirect and
  a tokenless POST still fails CSRF first.
- Policy failures are loud, never silent: a route naming a policy no
  `App::policy()` registered errors at first hit naming the policy, a
  closure verdict that is not `bool` errors naming the type (a truthy
  string cannot allow), and an `#[Auth]` whose arguments do not name
  exactly one policy string fails at route resolution instead of
  quietly degrading to login-only.
The multi-value header change is hardened on six review findings: `send()` emits every Set-Cookie in append mode, a scalar value included, where replace mode would have dropped a Set-Cookie already queued by `session_start()`; the conditional-GET miss path takes the first leaf of a list-valued ETag, mirroring what the page cache stores, so miss and hit compare with the same validator instead of the string `Array`; header names match case-insensitively everywhere they map (`withHeader()` replaces under the existing key's spelling, `withAddedHeader()` appends into the existing entry), and the constructor rejects input names that collide case-insensitively with another input key or a differently-cased default (`content-type` beside the default `Content-Type`), failing loud at the boundary instead of emitting both, with the page-cache format version bumped once so legacy stored rows carrying such a collision cannot 500 on a HIT; `Location` is single-valued, so the constructor and `withHeader()` reject a list for it and `withAddedHeader()` on it always throws; and `TestClient`'s cookie jar scans for the Set-Cookie name case-insensitively and parses Max-Age as an attribute whose value must equal 0 exactly, so a cookie whose value contains the text (`token=Max-Age=0`) survives and `Max-Age=10` never deletes.
The daily-QA hardening pass: `Response` validates header names as RFC 9110 tokens at construction and refuses integer-keyed lists with the map shape named; the 304 branch folds a foreign-spelling `x-kip-cache` back onto the one canonical key instead of dying on the case-collision guard; `Kip\Theme::cookie()` refuses cookie names and values outside the token shape, every theme cookie ships `HttpOnly`, and `Secure` rides a new scheme fact on `Request` (HTTPS or REQUEST_SCHEME, X-Forwarded-Proto only behind `trusted_proxy`; a forged proto can only tighten the sender's own cookie); `Redirects::safeReturn()` judges the percent-encoded spelling of dot segments, one browser-matching decode, so `/admin/%2e%2e/users` falls back while `/a/./b` still passes; the OAuth authorize URL appends `&` when the endpoint already carries a query string, and a simultaneous first sign-in with the same verified email now lands on the documented refusal instead of a constraint exception, other database failures still propagating; the S3 uploader refuses non-https endpoints except on a loopback host through the shared OAuth rule, which now accepts only `http` itself on a loopback (`ftp://localhost` no longer passes); the emailed password-reset token's audit redaction becomes one rule on Auth that both the kernel's audit path and `RequestLog::log()` apply, so even a caller that logs directly cannot persist the token; webhook signature comparison trims surrounding whitespace and uppercase hex is pinned; the page cache purges tagged pages with two set-based deletes inside one transaction, taking every tag row of a purged page with it; skeleton migration 009 gains the `user_id` index the OAuth identity cascade delete seeks; guide chapter 15 documents the signed-in nav lookup as the budget's one exception, pinned by the query-budget test. The pentest pass hardened the rest: the login throttle and the reset-flood caps claim their attempt slot in one statement (the count and the INSERT together), closing the check-then-act window a parallel burst could spend as full password verifications or queued reset emails; a reset token is consumed by its own hash inside the transaction, so two parallel submits of one link can no longer both land; the S3 streams transport never follows a redirect, where following would re-send the SigV4 Authorization header to the redirect target; the https fact is one rule, `Request::secureFromServer()`, shared by the kernel and both front controllers, honoring only the proxy-appended last hop of X-Forwarded-Proto; and the tutorial now calls the post editor login-only, which is what ships. The tutorial blog closes its comment-throttle gap too: the example config caps guest comments at 30 POSTs per minute under the `comments` prefix (the fixed-window limiter of chapter 6, counted before routing, past-cap answered 429), the tutorial's comments step teaches the one-line config, and the kernel's guest-POST note names the limiter as the spam owner instead of a TODO.

## [0.3.0] - 2026-09-18

The MVP batteries. Zero new
runtime Composer dependencies; every battery activates only when its
config key is present.

- SQL-file migrations with `-- up`/`-- down` sections, interleaved with
  `.php` migrations in the same ledger; every migration now runs in a
  transaction (SQLite transactional DDL), a failed migration leaves
  nothing applied and nothing recorded. `bin/kip serve` auto-migrates in
  dev.
- `Kip\Testing\TestClient`, an in-process test client for app authors
  (`get`/`post`/`postWithToken`/`postWithFile`, `actingAs`, cookie
  semantics that keep the page cache honest).
- Admin panel, server-rendered, zero-JS auto-CRUD over the live SQLite
  schema, default-deny `users.is_admin` gate, identifier whitelisting,
  rowid-based row URLs, mandatory CSRF. Enabled via the `admin` config
  key; `bin/kip user:create --admin` is the only grant path.
- File uploads, `Kip\Storage` with extension whitelist, finfo MIME
  matching, random server-side filenames, size caps; `Request::file()`.
- Mail battery, `Kip\Mailer` with log/mail/smtp transports and a
  header-injection guard; password reset (hashed single-use 30-minute
  tokens, throttle-shared, no account enumeration) wired into the
  skeleton; reset tokens redacted from the audit log.
- `bin/kip backup`, `VACUUM INTO` snapshots of every configured SQLite
  database, zipped into `app/backups/`.
- Documentation: design-decisions page, architecture and versioning
  pages, guide chapters 11–14 (testing, admin, uploads, email).
- Test backfill: direct coverage for `SessionStarter` (cookie flags,
  reference semantics, idempotent start) and the `bin/kip` CLI contract
  (usage/exit codes for the argument-validation arms). Suite: 109 → 188
  tests.

## [0.2.0] - 2026-09-18

- Lazy sessions. `session_start()` only fires the first time a request
  actually touches session data, keeping guest `GET`s that never touch the
  session cacheable.
- Origin-lane CSRF. Guest-facing forms (comments) are protected by
  same-origin verification (`Sec-Fetch-Site`, falling back to
  `Origin`/`Referer`) instead of a session-bound token; authenticated routes
  still require the CSRF token.
- Page cache with table-tag purge. Guest `GET` responses are cached and
  tagged with the database tables they read; writes to a table invalidate
  only the pages tagged with it, with a TTL safety net.
- ETag / conditional GET. Cached pages carry a strong `ETag`; a matching
  `If-None-Match` (weak `W/` prefix accepted) gets a 304 with an empty body.
- Pagination. `/posts` serves 20 per page via a cheap has-next probe
  (`LIMIT 21`, no `COUNT(*)`).
- Renamed the project to Kip (namespace, CLI, env vars, response headers).

## [0.1.1] - 2026-09-18

- Hardening batch: 11 fixes from a security/correctness review pass.
- Removed legacy MVC-Lite code that the 2011 framework carried forward.
- Added the MIT license.

## [0.1.0] - 2026-09-18

- Initial framework core and blog demo app: convention-based routing,
  SQLite by default, built-in auth with login throttling, CSRF protection
  on all non-GET requests, a per-request audit log, zero runtime
  dependencies, zero JavaScript.
- 61 tests.
