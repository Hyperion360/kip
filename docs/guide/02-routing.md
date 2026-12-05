# 2. Routing

Every URL maps to a controller method by convention, so most apps never
write a route. For the URLs convention cannot express, such as
`/sitemap.xml` or `/blog/<slug>`, register a [pattern route](#pattern-routes),
which is checked first. `Kip\Routing\Router::match()`
(`src/Routing/Router.php`) is the entire implementation.

## The convention

```
/controller/action/arg1/arg2/...
```

- **`controller`** defaults to `home`, **`action`** defaults to `index`.
  `/` maps to `HomeController::index()`, and that is its only spelling.
- The controller segment is converted to StudlyCase and suffixed with
  `Controller`: `posts` → `PostsController`, `blog-posts` →
  `BlogPostsController` (both `-` and `_` split words), resolved against
  `{controller_namespace}{Studly}Controller` (default namespace
  `App\Controllers\`). A separator must sit between two words: a
  controller segment that starts or ends with `-` or `_`, or doubles one,
  is a 404. The StudlyCase name must also match the declared class name
  exactly, so `/blogposts` does not reach `BlogPostsController`: PHP
  ignores case in class names, but the URL does not.
- Anything after the second segment becomes positional string arguments to
  the method: `/posts/show/42` calls `PostsController::show('42')`.

A controller can also live in a feature folder
(`app/Features/<Name>/<Name>Controller.php`), resolved by the same convention
after every plain namespace; the plain one wins when both exist. See
[Feature folders](03-controllers.md#feature-folders) in
[chapter 3](03-controllers.md).

## Lowercase-canonical URLs

Route matching is **case-sensitive lowercase-only**. There's no
case-insensitive fallback. `/Posts/Show/1` and `/POSTS/show/1` both 404,
the same as a URL for a controller that doesn't exist. This means every
page has exactly one canonical URL; there's no ambiguity to worry about for
caching or SEO. Consecutive slashes 404 too (`/posts//show/1` is not the
same as `/posts/show/1`). The whole point is one canonical form per page.

Alias spellings 404 the same way. A trailing slash is not trimmed away
(`/posts/` and `/posts/show/1/`), `/home` is not a spelling of the root
page (`/` is), an index action is reached only at the bare controller path
(`/posts/index` and `/posts/index/7` both 404), and a leading `//` never
routes (`//browse` is a 404, not the home page). Link to the home page as
`/` and to index actions at the bare controller path.

`Router::match()` whitelists the path itself before doing anything else:
```
^/(?:[a-z0-9_-]+(?:/[a-z0-9_-]+)*)?$
```
Anything outside `[a-z0-9_-]` in a path segment, including uppercase, is
a 404 before routing logic even runs.

## `"0"` is a valid argument

Segments are filtered to drop *empty* strings only, not falsy ones, so
`/posts/show/0` correctly calls `show('0')`, not `show()` with no
arguments. A naive `array_filter($parts)` would silently eat the literal
string `"0"` (PHP's classic falsy-string gotcha); the router explicitly
filters on `$p !== ''` instead.

## Verb attributes

A controller method with no verb attribute is **GET-only** by convention.
Add `#[Post]`, `#[Put]`, or `#[Delete]` (`Kip\Routing\{Post,Put,Delete}`) to
restrict a method to that verb instead:

```php
use Kip\Routing\Post;

#[Post]
public function store(): Response { /* ... */ }
```

If the route exists (controller + action + arg count all resolve) but the
verb doesn't match any attribute on the method, that's a **405 Method Not
Allowed** with an `Allow` header listing the verbs that would work, not a
404. A route that doesn't exist at all (no such controller, no such
method, or wrong argument count) is a 404. On an `#[Auth]` route, a guest
with the wrong verb gets the login redirect instead of the 405, so the
response does not confirm to a guest that the route exists.

Verbs follow the class hierarchy. An override in a subclass, or a method
implementing an interface signature or replacing a trait method, keeps the
verbs of the nearest declaration of that action that names any. A parent's
`#[Post] store()` stays POST-only in a subclass that overrides `store()`
without repeating the attribute, rather than falling back to GET. An
override that names its own verb uses that verb instead.

## `#[Auth]`

```php
use Kip\Routing\Auth;

#[Auth]
public function create(): string { /* ... */ }
```

Marks a method as requiring a logged-in session. The kernel checks this
*before* your controller is constructed: an unauthenticated request to an
`#[Auth]` route gets redirected to `/auth/login` without your code running
at all. `#[Auth]` also changes CSRF enforcement for that route, see
[chapter 6](06-security.md) for the two-lane model.

Attributes stack. `#[Auth] #[Post]` on one method is common for
create/update actions that must be both logged-in and POST-only.

To require login for every action in a controller, put `#[Auth]` on the
class instead. It also counts on a parent class, an interface or a trait,
so a base controller, a marker interface or a shared trait carrying
`#[Auth]` gates every controller that extends, implements or uses it:

```php
use Kip\Routing\Auth;

#[Auth]
abstract class AdminBase {}

final class ReportsController extends AdminBase
{
    public function index(): string { /* login required */ }
}
```

A method-level `#[Auth]` counts on any declaration of that action in the
hierarchy: an override in a subclass stays gated even if it leaves the
attribute off, and so does a method whose interface signature or trait
declaration carries it.

The router matches attribute names by their short name, without regard to
letter case or imports, so an `#[Auth]` you forgot to import still gates the
route rather than leaving it public. The flip side: an attribute of your own
named `Auth`, `Get`, `Post`, `Put` or `Delete`, in any namespace, is read as
Kip's. Give app attributes other names.

## `#[Json]`: JSON endpoints

Mark an action with `#[Json]` (`Kip\Routing\Json`) and anything it returns
that is not already a `Response` is wrapped as JSON instead of HTML:

```php
use Kip\Routing\Json;
use Kip\Routing\Post;

#[Json]
public function feed(): array
{
    return ['posts' => $this->posts->latest(10)];
}
```

The kernel encodes the return value with `json_encode(..., JSON_THROW_ON_ERROR
| JSON_UNESCAPED_SLASHES)` and sends it as a 200 with
`Content-Type: application/json`. An action returning a `Response` passes
through untouched, status and headers included, so a JSON action can still
set its own cache headers or stream a file.

`#[Json]` follows the same hierarchy rules as `#[Auth]`: put it on the
class to mark every action of an API controller, and it counts from
parents, interfaces and traits. It composes with `#[Auth]`, which still
requires a logged-in session exactly as for HTML.

### Reading a JSON request body

`Request::json()` (`src/Http/Request.php`) parses the raw request body:
an array for object and array documents, `null` for an empty body,
malformed JSON, invalid UTF-8, or a scalar document. The body contract is
an object or an array; nothing is silently repaired:

```php
#[Post]
#[Json]
public function create(): Response
{
    $in = $this->request->json();
    if ($in === null || !isset($in['title'])) {
        return new Response('{"error":"title required"}', 422,
            ['Content-Type' => 'application/json']);
    }
    /* ... */
}
```

A non-`GET`/`HEAD` request to a `#[Json]` action whose body claims a JSON
media type (`application/json`, `application/vnd.api+json`, parameters
allowed) but does not parse is answered **400 Malformed JSON body** before
the action runs. The guard runs after the CSRF check, so a tokenless POST
still gets the 403 and learns nothing about the body. An empty body passes
through; `json()` returns `null` and the action decides what that means.

### CSRF on JSON POSTs

Non-GET JSON routes follow the same two CSRF lanes as HTML ones (see
[chapter 6](06-security.md)): `#[Auth]` routes require the session token,
guest routes require same-origin proof. The token may travel as `_token`
in the POST body or in an `X-Csrf-Token` request header; the two are
equivalent, because a browser cannot set a custom header cross-site
without the CORS preflight the app has not granted. A logged-in request
from your own pages sends the header with the same `csrfToken()` value
the form field carries.

For tests, `TestClient::postJson()` posts a JSON body with that header;
see [chapter 11](11-testing.md). To publish these routes as a
machine-readable document, `kip openapi` does it from these same
conventions ([chapter 8](08-cli.md)); it covers convention routes.

## HEAD requests

`HEAD /posts` is served by `PostsController::index()`, the same method
that answers `GET /posts`. With the response body stripped afterward
(`Kip\App::handle()`, per RFC 9110 §9.3.2). You don't write a separate HEAD
handler, and a `HEAD` request to a GET-only route doesn't 404 or fall
through to a POST-only route by mistake. Headers and status code are
preserved; only the body is emptied.

## Argument-count matching

The router checks the target method's parameter count via reflection
before matching: too many URL segments (more than the method accepts) or
too few (fewer than the method's *required* parameters) both 404. A method
with an optional parameter (`function show(string $id, string $tab = 'main')`)
accepts either one or two trailing segments.

## Pattern routes

Convention cannot express `/blog/<slug>`, a top-level `/<slug>` page, or a
dotted file name like `/sitemap.xml`. Register those explicitly with
`App::route()` (or `Router::route()`); registered routes are checked before
convention matching:

```php
$app->route('/sitemap.xml', FeedController::class, 'sitemap');
$app->route('/blog/<slug>', PostController::class, 'show');
$app->route('/<slug>', PageController::class, 'show');
```

A literal segment is lowercase letters and digits with single `-`, `_` or `.`
separators, so `sitemap.xml` is legal. A `<name>` segment matches one segment
in the convention grammar (lowercase letters, digits, single `-` or `_`) and
arrives as a positional string argument, left to right. The first registered
route that matches wins, so list specific patterns before broad ones
(`/sitemap.xml` before `/<slug>`). Pattern routes are checked before
convention routes, so a broad pattern such as `/<slug>` shadows single-segment
convention controllers like `/posts` and the framework's `/admin` panel index
(a two-parameter pattern such as `/<a>/<b>` would capture `/auth/login`), and
it makes a POST to an unknown single-segment path answer 405 instead of 404. Registration fails loudly on a bad
pattern, an unknown controller or action, or a parameter count the action
cannot accept.

`kip openapi` lists convention routes only; pattern routes registered with
`App::route()` do not appear, and a convention path a pattern shadows is still
listed.

The target action is read exactly like a convention action: `#[Post]` and the
other verb attributes, `#[Auth]`, `#[Json]`, `#[CrossSite]`, the 405 on a
wrong verb, and HEAD served by GET. The login gate, CSRF check, and rate
limiter run unchanged. A POST to a dotted pattern route is counted by the
rate limiter's `'*'` fallback, which the convention grammar would otherwise
skip. The fallback counts by the request's first path segment, so a pattern
route that begins with a parameter (say `/<slug>`) is counted under each
request's own segment, not under one bucket for the route. Start a pattern
route that accepts POST with a literal segment if it needs its own rate limit.
A path no pattern matches goes to convention matching untouched, and dots stay a 404 there.

## Handling unmatched paths

Dotted and capitalised paths such as `/old.html` or `/About` never reach
convention matching, so an application cannot redirect legacy URLs from a
controller. `App::notFound()` is the hook for that. It takes one callable that
receives the `Request` and returns a `Response`, or `null` to fall through to
the standard 404:

```php
$app->notFound(function (Request $request): ?Response {
    return match ($request->path) {
        '/old.html', '/About' => Response::redirect('/about', 301),
        default => null,
    };
});
```

The handler runs for any request that matches no route, after routing fails
and before the 404 is built. It does not run for a matched route or for a 405,
with one exception: with `guest_verb_mismatch_as_404` on, a guest's wrong-verb
request to a gated route goes through the hook, because that option answers it
as an unknown path.
The rate limiter runs first, as for any request, and the response leaves
through the same path as every other, so headers added to responses apply to
it. The handler sees every verb (GET, HEAD, POST and the rest) and decides for
itself; a redirect is usually right for GET and HEAD only. GET and HEAD are never rate
limited, and the `'*'` fallback skips spellings no route can match, so keep
the handler cheap: look the path up in an in-memory map, not with a query per
request. Register it once per
`App`; a second call throws `LogicException`. An exception thrown by the
handler becomes the standard 500, and a return value that is neither `Response`
nor `null` is a `LogicException`.

### Hiding gated routes from anonymous callers

By default an anonymous request to a gated route (`#[Auth]`) with an
unsupported verb gets the login redirect, and a logged-in caller gets a 405
with an `Allow` header. Either answer differs from an unknown path, so a
caller can tell that the route exists. Set `'guest_verb_mismatch_as_404' => true`
in the app config to answer that anonymous request exactly as an unknown path
is answered: the `App::notFound()` hook if one is registered, else the standard
404 with no `Allow` header. The default is `false` and nothing changes unless
you opt in.

The trade-off: an anonymous browser that mistypes the verb on a gated route
(a GET to a POST-only action) sees a 404 instead of being sent to log in, and
the gated route's GET behaviour (the login redirect) still differs from a 404,
so this closes the verb-mismatch signal only. Logged-in callers and routes
that are not gated keep the 405.

## How it works

`Router::match(Request $request): ?RouteMatch` returns `null` on a 404
(handled by `App::process()`: the `App::notFound()` hook if one is registered, else `new Response('Page not found', 404)`),
throws `MethodNotAllowedException` on a verb mismatch (caught by
`App::process()` and turned into the 405), or returns a `RouteMatch`, the
resolved class, method, args, and whether `#[Auth]` was present. `App`
autowires and invokes the controller through `RouteMatch::invoke()`, which
just calls `$scope->make($class)->{$action}(...$args)` against a
per-request `Container` scope. See [chapter 3](03-controllers.md) for what
that means for your constructor.
