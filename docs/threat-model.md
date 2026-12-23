# Threat model

This page answers four questions: what Kip defends against when you keep its
defaults, what it trusts, what stays your app's job, and which limits are
known. Each defense names the test that enforces it, and `composer check-docs`
fails if a cited test is renamed or deleted, so no cited test can disappear
unnoticed.

The defenses cover the framework (`src/`) with its defaults. An app that
overrides a default (a wider upload `ext` list, a custom response header)
owns the result of that change.

## What Kip defends by default

| Defense | Enforced by | Details |
|---|---|---|
| A cross-site POST to a guest route is refused with 403 | `tests/AppTest.php::test_cross_site_guest_post_rejected` | [Chapter 6: two CSRF lanes](guide/06-security.md#two-csrf-lanes) |
| A same-site subdomain cannot POST to a guest route | `tests/AppTest.php::test_same_site_subdomain_is_rejected_on_guest_route` | [Chapter 6](guide/06-security.md#two-csrf-lanes) |
| A POST to an `#[Auth]` route needs the session's CSRF token, even from the same origin | `tests/AppTest.php::test_auth_post_route_requires_token_even_same_origin` | [Chapter 6](guide/06-security.md#two-csrf-lanes) |
| A CSRF token in the query string does not authenticate a cross-site POST | `tests/AppTest.php::test_csrf_token_in_query_string_is_rejected` | [Chapter 6](guide/06-security.md#two-csrf-lanes) |
| Signing in issues a new session id (no session fixation) | `tests/AuthTest.php::test_attempt_success_sets_user_and_regenerates_session_id` | [Chapter 6: sessions](guide/06-security.md#sessions) |
| The session cookie is HttpOnly and SameSite=Lax | `tests/SessionStarterTest.php::test_cookie_flags_are_httponly_lax` | [Chapter 6: sessions](guide/06-security.md#sessions) |
| Five failed sign-ins in 15 minutes refuse further sign-in, even with the right password | `tests/AuthTest.php::test_five_failures_throttle_login`, `tests/AuthTest.php::test_old_failures_expire` | [Chapter 6: login throttling](guide/06-security.md#login-throttling) |
| In production, a 500 never shows the exception message or the throwing file's path | `tests/AppTest.php::test_prod_error_hides_trace` | [Chapter 6: error modes](guide/06-security.md#error-modes) |
| A response carries `nosniff`, `SAMEORIGIN` framing, a referrer policy, and a base CSP by default | `tests/Http/ResponseTest.php::test_secure_default_headers` | [Chapter 6: security headers](guide/06-security.md#security-headers) |
| A page that touches the session is never stored in the page cache | `tests/App/CacheFlowTest.php::test_session_touching_pages_are_never_cached` | [Chapter 7: the page cache](guide/07-performance.md#the-page-cache) |
| A response that sets a session cookie is never stored in the page cache | `tests/App/CacheFlowTest.php::test_response_with_session_cookie_never_cached` | [Chapter 7](guide/07-performance.md#the-page-cache) |
| The admin panel admits only a user whose `is_admin` is exactly 1, compared and never cast: 0, 2, `'1x'`, `1.9`, `NULL`, and a missing column all deny | `tests/Admin/AdminFlowTest.php::test_non_admin_user_gets_403`, `tests/Admin/AdminFlowTest.php::test_is_admin_must_be_exactly_one`, `tests/Admin/AdminFlowTest.php::test_only_an_exact_one_opens_the_gate`, `tests/Admin/AdminFlowTest.php::test_missing_is_admin_column_fails_closed` | [Chapter 12: the security model](guide/12-admin-panel.md#the-security-model) |
| The apps' `users.is_admin` column refuses any write but integer 0 or 1, and the shipped `check_users_is_admin` migration adds that CHECK to an older app without changing who is an admin | `tests/Admin/IsAdminCheckTest.php::test_the_migration_refuses_any_is_admin_but_0_or_1`, `tests/Admin/IsAdminCheckTest.php::test_the_upgrade_migration_keeps_exactly_the_admitted_users` | [Chapter 12: the security model](guide/12-admin-panel.md#the-security-model) |
| An admin URL naming a table that is not in the schema is a 404 | `tests/Admin/AdminFlowTest.php::test_unknown_table_is_404` | [Chapter 12](guide/12-admin-panel.md#the-security-model) |
| The SQL browser refuses `sqlite_master` with a 404 | `tests/Admin/AdminSqlBrowserTest.php::test_sql_internals_are_404` | [Chapter 12: the read-only SQL browser](guide/12-admin-panel.md#the-read-only-sql-browser) |
| A SQL browser filter value is bound as data, never run as SQL | `tests/Admin/AdminSqlBrowserTest.php::test_a_filter_value_is_literal_data` | [Chapter 12](guide/12-admin-panel.md#the-read-only-sql-browser) |
| Password-reset tokens are redacted from the request log at write time | `tests/RequestLogTest.php::test_reset_token_paths_are_redacted_at_write_time` | [Chapter 14: the token in the URL](guide/14-email.md#guests-csrf-and-the-token-in-the-url) |
| A `.php` upload is refused | `tests/StorageTest.php::test_php_extension_rejected` | [Chapter 13: the threat model](guide/13-uploads.md#the-threat-model) |
| An upload whose content does not match its extension is refused | `tests/StorageTest.php::test_mime_mismatch_rejected` | [Chapter 13](guide/13-uploads.md#the-threat-model) |
| An upload is stored under a random server-chosen name, so a traversal filename goes nowhere | `tests/StorageTest.php::test_traversal_name_is_neutralized_by_random_naming` | [Chapter 13](guide/13-uploads.md#the-threat-model) |
| A webhook signed with the wrong secret fails verification | `tests/WebhookTest.php::test_rejects_a_signature_from_a_wrong_secret` | [Chapter 6: verifying signed webhooks](guide/06-security.md#verifying-signed-webhooks) |
| An empty webhook secret verifies nothing | `tests/WebhookTest.php::test_empty_secret_fails_closed` | [Chapter 6](guide/06-security.md#verifying-signed-webhooks) |
| A `Secret` value prints as `[redacted]` in dumps | `tests/SecretTest.php::test_print_r_says_redacted` | [Chapter 6: keeping secrets out of logs and dumps](guide/06-security.md#keeping-secrets-out-of-logs-and-dumps) |

## What Kip trusts

- **PHP and its extensions.** PDO, `finfo` (upload content checks), and
  `random_bytes` (tokens and upload names) are taken as correct.
- **The database engine.** Kip binds values and checks table and column
  names against the schema; it trusts the engine to honor both.
- **The web server.** Uploads in `public/uploads` are served as static
  files, so the server must never execute anything in that folder
  ([chapter 13: serving](guide/13-uploads.md#serving)).
- **The environment.** `KIP_ENV=dev` renders full stack traces by design;
  Kip trusts you to set it only on your own machine
  ([chapter 6: error modes](guide/06-security.md#error-modes)). Secrets come
  from the environment and are only as private as it is.

## What stays your app's job

Kip's scope ends at the framework, the skeleton, and the bundled example
([`SECURITY.md`](../SECURITY.md)). Your controllers, views, config, and
data are yours. Kip supplies the tools and cannot see an app that skips
them:

- Bind every value in your own queries; a string you concatenate into SQL
  is outside every defense above.
- Escape every value in a view with `$this->e()`
  ([chapter 4](guide/04-views.md)).
- Mark state-changing actions `#[Post]` and signed-in pages `#[Auth]`, so
  the CSRF lanes and the auth gate apply
  ([chapter 6](guide/06-security.md)).

## Known limits

These are published positions, not open bugs:

- **PDF uploads are allowed by default** and served from your origin, where
  some viewers run embedded script. Remove `pdf` from the list, or serve
  uploads with `Content-Disposition: attachment`, if that matters to you
  ([chapter 13](guide/13-uploads.md#how-it-works)).
- **The upload content check reads the file's head.** A real PNG with junk
  appended passes and keeps its junk; re-encode user images with
  `Kip\Image` when that matters ([chapter 13](guide/13-uploads.md#how-it-works)).
- **Five wrong passwords lock an account for 15 minutes, from any address.**
  The throttle counts failures per email as well as per IP, so anyone who
  knows a user's email can lock that account out; password reset keeps its
  own counter as the way back in
  ([chapter 6](guide/06-security.md#login-throttling)).
- **A request with none of `Sec-Fetch-Site`, `Origin` or `Referer` passes
  the guest CSRF lane.** That is the non-browser signature (a webhook, a
  script) and carries no CSRF victim; signed webhooks still verify their
  HMAC ([chapter 6](guide/06-security.md#verifying-signed-webhooks)).
- **Only the latest release gets security fixes.** Kip is pre-1.0 and does
  not backport ([`SECURITY.md`](../SECURITY.md)).

To report a weakness this page does not list, follow
[`SECURITY.md`](../SECURITY.md).
