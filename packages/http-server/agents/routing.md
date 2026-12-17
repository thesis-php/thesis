# Routing

The router entry point is `Server\Router`. Its route definitions, match results and public context key live in the
`Server\Router` namespace, and its routing tree is internal to that namespace.

## Registration and dispatch

- The `Router` constructor calls a private `register()` once per route.
  Registration parses the pattern once and indexes the route by each method. All requests share those results.
  Use a remainder route for catch-all dispatch so it appears in `match()` and the route list.
  `Router::$list` contains each registered `Route` once in input order.
- Import the PHPStan types `Handler` and `ClosureHandler` from `Server` for server handlers.
  Write route handler signatures inline. The `Server` and `Route` constructors accept a callable and store its closure.
- `$context->get(ROUTE_MATCH)` reads the match bound by the router for its handler.
  `RouteMatch` holds the registered `Route`. Each match keeps its own parameters when nested routers handle
  the same request.
- Special targets have no route match. Dispatch answers
  `OPTIONS *` with 204 and rejects authority-form `CONNECT` with 501 because the server does not implement tunnels.
- A method can be a numeric token. PHP casts decimal string array keys to integers, so convert method keys
  back to strings in `MethodNotAllowed`.
- On a method mismatch, dispatch adds OPTIONS to `Allow`. For OPTIONS it consumes any unclaimed request body
  so the connection can be reused and returns an empty 200. An explicit OPTIONS or any-method route handles
  its own body and response.

## Paths and methods

- Register `[/]` with the route. Trimming request paths would change the value captured by a remainder.
- At the root, an omitted suffix can follow an empty literal segment, so `//{id?}` also matches `/`.
- Match a complete path before checking the case-sensitive method. A more specific path owns its 405.
  On that path, try the exact method, GET for HEAD, then the null-method fallback with the original request method.
- Route an absolute URI with an empty path as `/`. Keep the empty path for `OPTIONS *` and authority-form `CONNECT`.
- Patterns contain decoded literals. Reject encoded slashes and NUL before decoding the raw request path once.
  Preserve empty segments, plus signs and dot segments. `Router` and standalone `StaticFiles` start with `getRawPath()`.
  Rejected: `getPath()` removes dot segments (`/a/../b` becomes `/b`) and leaves escapes such as `%20`
  encoded, while a file or route parameter can contain a space.

## Parameter requirements and lookup

- Match a requirement against its parameter value. Wrapping fragments together in capturing groups
  changes numbered backreferences and can mistake user-named captures for route parameters.
  Compound segments can share one expression when each parameter is unconstrained or repeats one
  supported character class. Use lazy repetitions to keep the shortest complete split. Fall back
  to independent matches for other fragments and when the combined match hits a PCRE limit.
  On PHP 8.6 aarch64, lookup of a 2048-digit serial followed by two letters took 8.15 µs instead
  of 1.57 ms (eight alternating pairs). Mixed lookup at 2048 iterations used 102.79M instructions
  against 111.27M with independent requirements throughout, and 4,800 more bytes of peak memory.
- Exact paths have their own table. Dynamic paths share segment prefixes. Try literal children before
  expressions, ordinary parameters and the remainder. Only try another branch after an incomplete path.
  After registration, index a final plain parameter by prefix only when its parent has no literal
  or expression children.
  Record which nodes have only literal children so lookup can skip all fallback checks there. The exact
  table stores the route and match per method, including HEAD for GET when there is no explicit HEAD.
  Together these changes cut Tally instructions for mixed lookup from 120.44M to 105.19M at 2048
  iterations on PHP 8.6 aarch64. Peak memory in that benchmark grew from 785,552 to 817,480 bytes.
  Rejected: using a compressed tree or generated PHP for every path. On small and medium sets of
  simple routes the tables won mixed lookup. Generated PHP won the large two-parameter case.
