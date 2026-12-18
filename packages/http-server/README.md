<!-- #region title -->
# Thesis HTTP Server
<!-- #endregion title -->

<!-- #region description -->
Async HTTP/1 server with routing and streamed bodies.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/http-server/php)](https://packagist.org/packages/thesis/http-server)
[![Release](https://img.shields.io/github/v/release/thesis-php/http-server)](https://github.com/thesis-php/http-server/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/http-server/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=http-server)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/http-server/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dhttp-server)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=http-server)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/http-server`](https://github.com/thesis-php/thesis/tree/main/packages/http-server).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

## Installation

```sh
composer require thesis/http-server
```

## Messages

Handlers receive a `Request` and return a `Response`. Each exchange has one request. Use `withHeaders()` and `withBody()` to derive a response.

`$request->query` is a PHP array parsed on first access with `parse_str()`.
For `?tag[]=a&tag[]=b`, `$request->query['tag']` is `['a', 'b']`. For `?tag=a&tag=b`, it is `'b'`.
Use `$request->uri->getRawQuery()` for the original query string.

Import `Thesis\Http\BodyReader` for the streaming interface and its built-in readers
`BodyReader\Bytes`, `BodyReader\File` and `BodyReader\Chunks`.

Message constructors, `withHeaders()` and `BodyReader\Bytes` trailers accept a `Headers` object or an array
mapping each field name to a string or list of strings.

Requests and responses default to `Thesis\Http\EMPTY_BODY`, a reusable empty body with empty trailers.
The read-only `$request->body` implements `Thesis\Http\Server\RequestBody`. The server provides the only implementation.
Read the decoded payload once. Use `$request->body->readBytes()` to collect it, choose a JSON or form helper,
or iterate over `$request->body` for chunks of up to 8192 decoded bytes.
Use `$request->body->getIterator(chunkSize: 4096)` to change the maximum.

```php
foreach ($request->body as $bytes) {
    $file->write($bytes);
}
$trailers = $request->body->trailers();
```

Call `$request->body->drain()` to discard each chunk and make the final trailers available.
Checking `$request->body->trailers()` alone leaves the body available. Pending trailers raise `LogicException`.

Check `$request->body->isClaimed` to see whether another consumer has already claimed the body.
Reading, draining, obtaining an iterator, taking the reader or calling `$request->echo()` sets it to `true`
immediately, even before the first byte is read. It stays `true` after a failure.
A second attempt throws `LogicException`, even for an empty body.

For direct access to the decoded stream, call `$reader = $request->body->takeReader()`.
Read the final fields with `$reader->trailers()` at EOF and close the reader when done.
To stream the body and its trailers directly into a response, use `$request->echo()`.
After either handoff, `$request->body->trailers()` throws `LogicException`.
The server closes the reader when the exchange ends, before it dispatches `RequestEnded`.

On responses, `takeBody()` transfers the reader to its caller. Metadata copies share that handoff.
Dropping the last response copy closes an unclaimed body.
Read the transferred body with `$body->read(8192)` until it returns `null`, then call `$body->trailers()`.
Close the reader when done.

Supply ready trailer fields with `new BodyReader\Bytes($bytes, $trailers)`. A streaming response can determine
its fields while reading. Read the response body to EOF before asking for the final fields.

For server-sent events, pass an iterable of formatted SSE chunks or a closure returning a generator to
`Response::eventStream()`. It sets `Content-Type: text/event-stream` and `Cache-Control: no-cache`
and streams the chunks through `BodyReader\Chunks`. The constructor calls
the closure. The first read starts iteration. A generator can return a `Headers` object with its final trailers. A generator that returns
no value supplies empty trailers. For generators and factories, `trailers()` becomes available at EOF.
Each non-empty chunk is available before the body asks for the next one.

```php
return Response::eventStream(static function () use ($events) {
    foreach ($events as $event) {
        yield 'data: '.json_encode($event, JSON_THROW_ON_ERROR)."\n\n";
    }
});
```

Use `Response::json($value, status: Status::CREATED)` to encode a PHP value as `application/json`.
Use `Response::html($body)` for a UTF-8 HTML string or stream.
Use `Response::text($body)` for a UTF-8 plain text string or stream (`text/plain; charset=utf-8`).
For a local file, use `Response::html(new BodyReader\File($path))`.
The body opens the file and gets its size from the same handle. All three response factories default to status 200.
Use `withAddedHeaders()` to append field lines to the response, or `withHeader()` to replace its `Content-Type`.

Both `$request->body->readBytes()` and `$request->body->readJson()` collect up to 8 MiB of decoded bytes by default.
Overflow and read failures close the reader. JSON objects decode to associative arrays by default.
Pass `associative: false` for `stdClass`. The decoder adds `JSON_THROW_ON_ERROR` to the supplied flags,
so decoding failures throw `JsonException`.

```php
$value = $request->body->readJson(associative: false, limit: 64 * 1024);
return Response::json($value);
```

For an `application/x-www-form-urlencoded` request, call `$request->body->readUrlEncodedForm()` after checking
the media type in your handler. It takes the body once and returns an array with the same field rules as
`$request->query`. Pass `limit:` to change the byte limit (8 MiB by default).
Exceeding the byte limit or PHP's input limits throws `OverflowException`. If the server locks `display_errors` on,
form decoding throws `RuntimeException` because PHP silently drops fields over its nesting limit.

Use `$request->body->readMultipartForm()` to stream a multipart/form-data body as `Thesis\Http\Server\MultipartPart`
objects in wire order. Names are literal and may repeat. Each part is a reader with a field name, an optional
client-supplied filename and an optional content type. Finish using the part before advancing.
The next iteration skips any unread bytes. Closing an unfinished part abandons the form.

```php
foreach ($request->body->readMultipartForm() as $part) {
    if ($part->name === 'attachment') {
        while (($bytes = $part->read(8192)) !== null) {
            $destination->write($bytes);
        }
    }
}
```

`maxParts` defaults to 1000 and `maxHeaderBytes` to 16 KiB per part. The server's body limit
also applies. Catch `InvalidMultipartForm` around the loop to handle malformed or truncated forms
and multipart parsing limits. Delimiter lines allow up to 1024 bytes of trailing whitespace.

Use `Response::movedPermanently('/new')` for a 301 redirect or `Response::found('/new')` for a 302.
Clients may follow either with a GET after a POST.
After handling a POST, return `Response::seeOther('/result')` (303) to direct the client to GET the result page.
Use `Response::temporaryRedirect('/new')` for a 307 redirect or `Response::permanentRedirect('/new')` for a 308.
Both set the `Location` header and return an empty body. A client following either redirect preserves the request method.

## Cookies

~~~php
return Response::seeOther('/settings')->withAddedCookie(new SetCookie('theme', 'dark'));

// To delete it on a later request:
return Response::seeOther('/settings')->withAddedCookie(SetCookie::expire('theme'));
~~~

See [cookie fields](https://github.com/thesis-php/http#cookies), [headers](https://github.com/thesis-php/http#headers) and [streamed bodies](https://github.com/thesis-php/http#bodies).

## Server

Serve HTTP/1 requests on one or more TCP or Unix listeners. Each connection runs in its own task.
Requests on the same connection run in order. The handler receives a `Thesis\Http\Server\Request`
and a `Thesis\Http\Server\Context` with the server’s error handler and dispatcher. The request exposes the accepted socket’s
`localAddress`, `remoteAddress` and negotiated `tls`. The handler returns a `Thesis\Http\Server\Response`.
`Thesis\Http\Server` defines two PHPStan types for this signature. The server constructor accepts
`Handler` and stores the resulting closure as `ClosureHandler`. Import the latter with
`@phpstan-import-type ClosureHandler from \Thesis\Http\Server`.

### Routing

Build a `Router` once and pass it directly to `Server`. The constructor accepts an iterable of routes. Pass one method, a non-empty list of methods, or `null` to each `Route`. Named constructors such as `Route::get()` and `Route::post()` cover every method in `Method`.
Use `Route::any()` for the fallback. Each route handler receives the request
and a context with the selected `RouteMatch` bound to the public `ROUTE_MATCH` key.
Use `$context->get(ROUTE_MATCH)?->param($name)` to read one decoded parameter. It returns null when the parameter is absent or the context has no match.
Each nested router passes its own match to its handler. The outer handler keeps its match. Read the selected method from `$match->method` and the registered pattern from `$match->route->pattern`.
`param($name)` returns a decoded parameter or null, and `$match->params` contains all parameters.

```php
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Router;
use Thesis\Http\Server;
use const Thesis\Http\Server\Router\ROUTE_MATCH;

$router = new Router([
    Route::get('/users/me', static fn() => Response::text('Current user')),
    Route::get('/users/{id}', static fn($request, $context) =>
        Response::text($context->get(ROUTE_MATCH)?->param('id') ?? '')),
]);

$server = new Server(new Config(8080), $router);
```

Patterns start with a slash. A placeholder such as `{user_id}` consumes a nonempty segment.
Names start with an ASCII letter or underscore and may also contain digits. Each name occurs once.
Use trailing optional segments (`/archive/{year?}/{month?}`) or capture the remaining path
with a final `{path+}` (nonempty) or `{path*}` (possibly empty). The remainder keeps its slashes.
Omitted optional parameters are absent unless supplied in the route's `defaults` string map.

A segment can combine literals and parameters, for example `/reports/{year}-{month}.csv`.
Pass PCRE fragments by parameter name in `requirements`, for example `['year' => '[0-9]{4}']`.
A requirement matches its parameter, including slashes for a remainder. The router tries literal, constrained or compound,
ordinary parameter, then remainder at each position. Overlapping expressions at the same
position are tried in registration order. An explicit endpoint precedes an omitted suffix.
Duplicate method and path shapes fail during construction.

`$router->list` contains the original `Route` objects in registration order. A route with several methods appears once.

`$router->match($request)` selects a route without calling a handler or emitting an event.
On success it returns a `RouteMatch`. Read the registered route from `$match->route` and the decoded parameters from `$match->params`.
An invalid path returns `RouteFailure::BadPath` (400), an unknown path returns `RouteFailure::NotFound` (404),
and a method mismatch returns `MethodNotAllowed`. Its `$allowedMethods` lists the methods that have a handler for the selected path.
An explicit HEAD wins over the GET fallback. A route with `methods: null` handles any remaining method
for the selected path and reports the request's method in `RouteMatch`. Only one such route may occupy a path shape.
For example, `Route::any('/storage/{path+}', $proxy)` forwards custom methods such as PROPFIND.
If the selected path has no handler for OPTIONS, the router consumes any unclaimed request body and returns an empty 200.
Its Allow header lists the methods for that path, including OPTIONS and any implicit HEAD. Other method mismatches
return 405 with the same Allow header.
The context's error handler handles unknown paths (404). To serve files on remaining paths, register a GET route for `/{path*}`.

Matching uses the raw URI path. Dot segments, plus signs and trailing slashes keep their meaning.
End a pattern with `[/]` to accept one optional slash. For example, `/docs[/]` matches both `/docs` and `/docs/`.
A remainder must end its pattern and captures trailing slashes itself.
An absolute URI with an empty path matches `/`. The special targets `OPTIONS *` and authority-form `CONNECT` have no route path.
The router answers the former with 204 and the latter with 501.
Percent escapes are decoded once. An invalid escape, an encoded slash or a NUL yields 400.
For example, `/users/a%252Fb` passes `a%2Fb` to the handler.

The server uses `Server\ErrorHandler\HtmlPage` by default for routing errors and server-generated 500 responses.
For an API, pass `ProblemDetails` when creating the server.

```php
use Thesis\Http\Server\ErrorHandler\ProblemDetails;

$server = new Server(
    config: new Config(8080),
    handler: $router,
    errorHandler: new ProblemDetails(),
);
```

`ProblemDetails` returns [RFC 9457 Problem Details](https://www.rfc-editor.org/rfc/rfc9457.html) with
`Content-Type: application/problem+json`. For example, a missing route produces
`{"status":404,"title":"Not Found"}`. The handler omits `title` when the reason phrase is unknown.

To customize the response, implement `Server\ErrorHandler`.

```php
use Thesis\Http\Server\ErrorHandler;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;

$errorHandler = new class implements ErrorHandler {
    public function handleError(int $status, Request $request): Response
    {
        return Response::text("Error $status", status: $status);
    }
};

$server = new Server(
    config: new Config(8080),
    handler: $router,
    errorHandler: $errorHandler,
);
```

Return the supplied status. The router sets `Allow` on a 405. Protocol rejections still have an empty body.
An explicit error response from an application handler passes through as returned.

### Static files

Pass `StaticFiles` directly to the server to serve a directory at `/`. Use `mount()` to serve it under a prefix
or `mountFile()` to publish a file under a different URL. Both accept GET, HEAD and OPTIONS.
Directory requests look for `index.html` then `index.htm`. Set `indexes: []` to disable index lookup.
When a static route matches but the file is missing, the server’s error handler handles the 404.

```php
use Thesis\Http\Server\Router;
use Thesis\Http\Server\StaticFiles;

$files = new StaticFiles(
    directory: __DIR__ . '/public',
    indexes: ['home.html'],
    mimeTypes: ['html' => 'text/html; charset=utf-8', 'map' => 'application/json'],
);
$router = new Router([$files->mount('/assets'), $files->mountFile('/favicon.ico', 'icons/site.ico')]);
```

Use lowercase extensions as keys in `mimeTypes`. Each value is the complete media type, including any parameters.
It applies to the response and to each part of a multipart range. Unknown extensions use `application/octet-stream`.
Set `Cache-Control` in application middleware. Apply the same policy to 200, 206 and 304 responses for an asset. Responses carry `ETag`, `Last-Modified` and `Accept-Ranges: bytes`.
GET and HEAD evaluate `If-Match` before `If-Unmodified-Since`, then `If-None-Match` before `If-Modified-Since`.
A failed `If-Match` or `If-Unmodified-Since` returns 412. A cache validator match returns 304 with an empty body.

GET supports closed, open-ended and suffix byte ranges. Overlapping and adjacent ranges coalesce.
A single part streams with `Content-Range`. Several parts stream as `multipart/byteranges` from the same open file.
If every range misses, the server returns 416 with `Content-Range: bytes */length`. It ignores malformed requests
and lists with more than 16 members. Empty list members count toward this limit and are skipped.
A nonzero suffix on an empty file returns an empty 200. HEAD ignores Range. Only an exact strong `If-Range` tag authorizes a partial
response. A date has insufficient precision for this check. For a GET with `Range: bytes=…`, EncodeResponse selects identity for the file, including
conditional and full responses, and returns 406 if the client forbids identity.

Each handler caches up to 128 open file versions, with a total content budget of `cacheBytes` (4 MiB by default).
Files up to 64 KiB get a content hash and can be buffered. With `cacheBytes: 0`, the handler still reads these files on a cache miss to compute the ETag, then discards the bytes.
Each cached version holds one open file descriptor, even with a zero content budget. Each mount with its own handler
has its own limit of 128 cached descriptors. Active responses can hold additional descriptors after eviction.
Large files get an opaque strong tag without a content scan. By default this tag lasts while the version stays
in the handler's cache. Eviction or restart can cause a full download. During the second in which a file changes,
the handler bypasses cached metadata because two writes can share a timestamp. For immutable release directories,
pass a distinct `assetBuildId` per deployment to keep large-file tags stable across requests, evictions and workers
on the same filesystem.

Publish files by atomic replacement so an active download finishes from its original descriptor. The handler
resolves the document root and checks its boundary on every request, including for index files. Use a tree
controlled by trusted writers because path resolution and opening the file are separate operations.

### Streaming echo

```php
use Thesis\Async\Group;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Config;
use Thesis\Http\Server;
use function Thesis\Async\awaitShutdownSignal;
use function Thesis\Async\async;

$server = new Server(
    config: new Config(8080),
    handler: static fn(Request $request) => $request->echo(),
);

async(static function (Group $group) use ($server) {
    $server->start($group);
    awaitShutdownSignal();
    $server->stop();
});
```

The response reads from the incoming body as it is written. A chunked request's trailers become available
after its terminating chunk. The server reads them from the body and writes them in the last chunk of the response.

With the server above running, send two requests with one curl process. The first uses chunked transfer encoding.
Curl prints the number of new connections it opened for the second request; expect zero.

```sh
curl --http1.1 -sS -H 'Transfer-Encoding: chunked' --data-binary 'one' http://127.0.0.1:8080/first \
  --next -sS --data-binary 'two' -w '\nnew connections: %{num_connects}\n' http://127.0.0.1:8080/second
```

### Server middleware

Use `Pipeline::wrap()` to wrap a handler and pass it to the server. It collects the middleware from an iterable
in iteration order, ignoring keys. An empty iterable returns the original handler. The same handler can serve
concurrent requests.

```php
use Thesis\Http\Server;
use Thesis\Http\Server\Middleware\Pipeline;

$pipeline = Pipeline::wrap($handler, [$accessLog, $authorization]);
$server = new Server($config, $pipeline);
```

By default the server accepts gzip and deflate when ext-zlib is available.
Pass a list to select the accepted codings, or pass `decoders: []` to disable request decoding.

```php
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Server;

$server = new Server($config, $handler, decoders: [new Gzip()]);
```

The server checks the whole Content-Encoding list and applies decoders in reverse order.
Unsupported codings and chains longer than `maxCodingLayers` (default 4) receive 415 with the supported names
in Accept-Encoding. Request headers describe the incoming representation.
A supplied Content-Length measures the encoded payload. Each decoder limits its output to `maxBodyBytes`.
Malformed streams raise a read error. Before the final response starts, the server returns 400 for malformed input
and 413 for excess size. Read to EOF to validate the whole upload before reporting success.

`EncodeResponse` uses the request’s `Accept-Encoding` to select a response encoding. It streams the compressed
body, sets `Content-Encoding` to the selected coding and removes the original length. Compression weakens strong ETags and removes
digests of the original bytes. The middleware adds `Accept-Encoding` to `Vary` on eligible responses, including
when the client receives the original body.

Supply implementations of `Thesis\Http\ContentDecoder` and `Thesis\Http\ContentEncoder` independently.
Each declares a non-empty list of lowercase HTTP tokens in `$names` and wraps a `BodyReader` through `decode($body, $maxDecodedBytes)`
or `encode($body)`. The first name is sent in response headers. All names are accepted case-insensitively.
For example, `Gzip` declares `['gzip', 'x-gzip']` and sends `gzip`. Keep per-stream state on the returned body. Response negotiation uses the client’s weights
and breaks ties between encoders in registration order. To also accept HTTP `deflate`, pass `[$gzip, new Thesis\Http\ContentCoding\Deflate()]` to
the server constructor’s `decoders` argument or `EncodeResponse`. Deflate uses a single zlib-wrapped stream, including its checksum.

The first middleware receives the request first and the response last.
Each layer receives `handle(Request $request, Context $context, Pipeline $pipeline)`. It can use
`$context->errorHandler->handleError(403, $request)` to format an error with the server’s configured error handler.
Server middleware can return a response directly or call `$pipeline->proceed()`. After that call returns or throws,
the middleware can call `$pipeline->proceed()` again while its own `handle()` is running. Overlapping calls to the
same `$pipeline` and calls after its `handle()` has returned or thrown raise a `LogicException`.

Each call starts at the same next layer with the original request. Calling `$pipeline->proceed()` passes the context
received by this middleware. Share one key instance between the middleware and handler. Keep it alive as long as
any context containing its binding, since PHP may reuse the object ID after the key is destroyed. A constant does this:

```php
/** @var \Thesis\Http\Server\ContextKey<User|null> */
const CURRENT_USER = new \Thesis\Http\Server\ContextKey(null);
```

Authentication middleware can call `$pipeline->proceed($context->with(CURRENT_USER, $user))`. The handler reads
`$context->get(CURRENT_USER)`, which returns the bound user or the key’s default (`null` here).
Use `$context->has(CURRENT_USER)` to check for an explicit binding, including one set to `null`. Each binding produces a new context,
so a later call to `$pipeline->proceed()` still uses the original bindings.

Retries share the original body consumption. If middleware has already claimed it, a retry can still inspect the
request metadata.

When a handler deserializes the body into a DTO, retry the operation that uses the DTO after deserialization.
A retry runs downstream code again, so any side effects from an earlier attempt must be safe to repeat.

#### Cross-origin requests

Use `Server\Middleware\Cors` to share responses with browser code from other origins. Origins match exactly,
including scheme and port. Pass `['*']` for public access, or list origins explicitly to allow credentials.
Methods default to GET and HEAD. List any additional request header names a browser may ask to send.

```php
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Middleware\Cors;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Router;

$cors = new Cors(
    origins: ['https://app.example'],
    methods: ['PATCH'],
    headers: ['Content-Type'],
    credentials: true,
    exposeHeaders: ['ETag'],
    maxAge: \Thesis\Time\sec(600),
);

// Use one policy for the whole router, including routing errors.
$handler = Pipeline::wrap($router, [$cors]);

// Or register the policy only on the routes that share it.
$router = new Router([
    Route::patch('/items/{id}', Pipeline::wrap($updateItem, [$cors])),
    Route::options('/items/{id}', Pipeline::wrap(static fn() => new Response(204), [$cors])),
]);
```

Use `exposeHeaders` to let browser code read additional response headers. Set `maxAge` to let the browser
reuse a successful preflight for up to that duration, rounded down to whole seconds. By default, Cors omits
`Access-Control-Max-Age`. Pass `\Thesis\Time\ZERO_DURATION` to send an explicit zero.

A preflight is an OPTIONS request with both Origin and Access-Control-Request-Method. Cors answers it
before calling the next handler, with 204 when the origin, method and requested headers are allowed,
or 403 otherwise. Place Cors before authentication middleware so the preflight can reach it.
Other requests reach the handler as usual. Cors grants browser access to the returned response
only for an allowed origin and method. The handler remains responsible for authorization.

### Connection lifetime

The server constructor takes a `Config` and the request handler and does no I/O.
Pass an integer port to listen on `127.0.0.1`. With `new Config(0)`, the OS chooses the port.
To specify the address, pass a string such as `'0.0.0.0:8080'` or `'[::1]:8080'`, or pass an `InetAddress`.
Import `TcpEndpoint`, `UnixEndpoint` and `TrustedProxy` from `Thesis\Http\Server\Config`.
For Unix, pass an absolute socket path such as `'/run/app.sock'`. Use `UnixEndpoint` for a relative path.
Both endpoint types let you set `backlog`, which defaults to 511. `TcpEndpoint` also takes `reusePort` and `noDelay`.

`$server->start($group)` binds the endpoint and returns once the server is ready. A bind failure throws
`Thesis\Net\ListenFailed` from `start()`. With TCP port zero, `$server->address` gives the assigned port.

For several listeners, pass a non-empty list of endpoints in bind order. Each endpoint can override
the TLS settings and connection limit from `Config`. Each listener counts its own connections.

```php
$config = new Config(endpoints: [
    new TcpEndpoint(new InetAddress('0.0.0.0', 8080)),
    new TcpEndpoint(new InetAddress('0.0.0.0', 8443), tls: $tls, maxConnections: 256),
]);
```

The server binds every endpoint before accepting requests. If a bind fails, it releases all sockets
opened by that start. Read the bound addresses from `$server->addresses` in configuration order.
`$server->address` gives the first listener's address. Each listener emits its own lifecycle events.
Stopping the server closes all listeners before waiting for active exchanges under one shutdown deadline.

Call `$server->stop()` from a task outside the server to stop accepting clients and wait for shutdown.
Request handlers and server event subscribers run in tasks that shutdown must wait for.
To initiate shutdown from either one, signal the task that owns the server and let it call `stop()`.
The server closes idle sockets and lets active handlers
and response writers finish until the shutdown deadline. Cancelling the owning async group also cancels its active handlers and closes their sockets.
The example uses ext-pcntl and handles SIGINT and SIGTERM by closing the listener.

If the handler throws
before the final response starts, the client receives a 500. Once a final response has started,
a failure closes the connection. Each connection runs independently of the others.

The event loop watches each connection for peer shutdown. After the request body is complete,
EOF or a transport read failure cancels the connection task. This interrupts cancellable waits such as `delay()`. A client that shuts down its
write side can therefore lose its response. If bytes of a pipelined request arrive, the server saves them
for the next exchange and stops watching for the rest of this one.

An echo or another streaming response may still read the request body after the handler returns.
After writing the response, the server can reuse the connection if the unclaimed request body has a
`Content-Length`, all its bytes are already buffered and no `100 Continue` is pending.
It skips exactly those bytes. Other unread request bodies cause the connection to close.
A fixed-length request is complete when its final payload byte is read. A chunked request is complete when
the decoder has consumed the terminating chunk and all its trailers.

### Worker placement

To serve one TCP port from several processes on Linux, set `reusePort: true` on each `TcpEndpoint`.
The kernel distributes new connections among the workers. Each keep-alive connection stays with the
worker that accepted it.

On a dedicated host with one worker per available CPU, try pinning each worker to a different CPU
if the workers spend time waiting to run. For example, start one worker with
[`taskset -c 6 php server.php`](https://man7.org/linux/man-pages/man1/taskset.1.html) and another on CPU 7.
Choose CPU IDs from the process's allowed set, which can have gaps in a container.
Compare p99 and CPU time per response at the same request rate. Check the busiest worker too.
Pinning limits where it can run, and two logical CPUs can share a physical core.

### Server events

The server uses an empty dispatcher by default. Pass a `Thesis\Dispatcher` as the named `dispatcher` argument to observe events.
Subscribe by the event class in `Thesis\Http\Server\Event`. Listeners run synchronously in the emitting task. Handlers and middleware can publish their own events to the same dispatcher with `$context->dispatcher->dispatch($event)`.

| Event | When the server dispatches it |
| --- | --- |
| `ServerStarted` | The listener is ready. The event carries its bound `address` and `isTlsEnabled` flag. |
| `ServerStopping` | The listener has closed and graceful shutdown starts, with the number of open connections and the shutdown timeout. |
| `ServerStopped` | The serving group and its connection tasks have finished. Includes the number of open connections forced closed at the shutdown deadline. |
| `ConnectionAccepted`, `ConnectionClosed` | A connection task starts or releases its socket. Both carry the local and remote addresses. |
| `RequestHeadRejected` | The parser rejected the head, before the server attempts the error response. Carries the status and parser diagnostic. |
| `RequestStarted` | The server accepted a parsed request head. Carries the request, including when the server will reject its size or expectation. |
| `RouteMatched` | The router is about to invoke a matched handler. Carries the request and the match, including the selected route method. |
| `RequestEnded` | Processing of a parsed request ended, including cancellation and failed writes. Carries the response selected for writing and the intended final status when available, whether the whole response was written, and elapsed time since the parsed head. |
| `TlsHandshakeFailed`, `ConnectionHandlingFailed` | An exception escaped TLS negotiation or HTTP processing. A listener can accept both with the union type `TlsHandshakeFailed\|ConnectionHandlingFailed`. Each carries the original exception and the connection addresses. |

A failure in a `ConnectionAccepted` subscriber closes that connection and emits `ConnectionHandlingFailed`.
If a subscriber throws while reporting a connection failure, TLS failure or connection close, other connections
continue serving. The server calls PHP’s `error_log()` once with the event name and subscriber error.
For a failure event it includes the original error too. Cancellation still propagates.

Request events begin once the server has parsed the head. A malformed request head never starts an exchange. A handler exception followed by a successful 500 write produces
both a finished request and a server error. A handler that returns a 500 produces only the normal request events.
If preparing or sending the 500 response also fails, a `ConnectionHandlingFailed` subscriber can read those errors
with [`Thesis\Suppressed::all($event->error)`](https://thesis-php.dev/suppressed/#reading-failures).
The server dispatches `RequestEnded` directly when processing leaves the exchange, including on cancellation.
Read `$event->response?->headers` for application response headers. The writer has already taken the body.
If a write fails, `$event->isResponseWritten` is false even when `$event->response` holds a response.
Cancellation before response selection leaves `$event->response` null.
Every request event carries the same request object for its exchange. Use the object as a key to correlate events.
Obtaining the request body iterator or reading the request in a listener claims its body.

### Request IDs

The first read of `$request->id` calls the server’s request ID generator with the request headers.
Later reads return the same string. When constructing a request directly, pass a non-empty string to set its ID
immediately, for example `new Request('GET', '/', id: 'local-42')`. Both access log records include it as `request_id`.
To send that same ID to the client, wrap the handler with `AddRequestIdToResponse`:

```php
use Thesis\Http\Server\Middleware\AddRequestIdToResponse;
use Thesis\Http\Server\Middleware\Pipeline;

$handler = Pipeline::wrap($handler, [new AddRequestIdToResponse()]);
```

The middleware replaces every existing `X-Request-Id` value in the returned response.
Pass a header name to its constructor to use another response header.
For a custom ID, the middleware throws `ValueError` if the header would trim spaces or tabs or reject the value.

By default the server accepts a single `X-Request-Id` of 1 to 128 ASCII letters, digits, dots, underscores or hyphens.
For a missing, repeated or invalid field, its fallback is `new WithRandomPrefix(new Sequential())`.
`Sequential` returns `1`, `2` and so on. Pass `first` to select a non-negative starting value.
Calling `next()` after `PHP_INT_MAX` raises `TypeError`.
`WithRandomPrefix` adds the same random prefix to each ID. The `separator` defaults to `'-'`.
Pass `''` to join the prefix and ID directly.
Its `bytes` parameter defaults to 16. Each byte contributes two hexadecimal digits.
Pass a `Server\RequestIdGenerator` to the server constructor to choose how IDs are generated.
Its `next(Headers $headers)` method must return a non-empty string without suspending.
To read another header, configure `FromHeader`:

```php
use Thesis\Http\Server\RequestIdGenerator\FromHeader;

$server = new Server(
    config: $config,
    handler: $handler,
    requestIdGenerator: new FromHeader('X-Correlation-Id'),
);
```

### Server logging

Pass a PSR-3 logger to `ServerLog`. It logs startup and shutdown at info, HTTP failures at error,
and TLS failures and rejected request heads at debug. The TCP startup message includes a URL with the bound port.
Wildcard listeners use a loopback URL and keep the bound address in the log context.

Register `AccessLog` to log requests. Each `RequestStarted` produces a debug record with its
method and path.
The info record at completion adds the status, write outcome and duration in milliseconds. Both records omit the query string.

```php
use Thesis\Dispatcher;
use Thesis\Http\Server;
use Thesis\Http\Server\AccessLog;
use Thesis\Http\Server\ServerLog;

$dispatcher = new Dispatcher([
    new ServerLog($logger),
    new AccessLog($logger),
]);
$server = new Server($config, $handler, dispatcher: $dispatcher);
```

### Behind Nginx

Configure one trusted peer on the TCP endpoint. Use the public authority (including a non-default port)
as the Host sent upstream. For a site at `https://example.com`:

```php
$endpoint = new TcpEndpoint(
    address: new InetAddress('127.0.0.1', 8080),
    trustedProxy: TrustedProxy::xForwardedFrom('127.0.0.1'),
);
```

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Connection "";
    proxy_set_header Host example.com;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
}
```

The proxy must overwrite both fields for every request. Missing, repeated or invalid values receive
400, including address lists. Other peers' forwarding fields have no effect. For a path with Host,
`$request->uri` uses the external scheme. An absolute target with a conflicting scheme receives 400.
An HTTP/1.0 path without Host and an authority-form CONNECT target retain their schemeless URI.
The handler reads the client IP from `$request->clientIp`. For direct TCP requests the client IP
is the peer IP, and for Unix sockets it is null. The remote address and TLS details describe the socket.

### Limits

Pass limits and timeouts as named arguments of `Config`, for example `new Config($endpoint, maxConnections: 256)`.
Sizes count bytes. Durations use `Time\Duration`, for example `Thesis\Time\sec(5)`.

| Option | Default | Applies to |
| --- | --- | --- |
| `maxConnections` | 1024 | Accepted connections, including idle ones |
| `maxRequestsPerConnection` | `null` (unlimited) | Set a positive integer to limit requests per connection |
| `maxHeadBytes` | 64 KiB | The request line and fields, including the terminating empty line |
| `maxBodyBytes` | 16 MiB | Payload after decoding HTTP/1 framing |
| `headTimeout` | 10 s | Receipt of the complete head |
| `idleTimeout` | 30 s | Waiting for the next request on a persistent connection |
| `minBodyBytesPerSecond` | `null` (disabled) | Minimum incoming transport rate during body reads |
| `bodyIdleTimeout` | 30 s | A transport read while receiving the request body |
| `writeTimeout` | 30 s | A transport write |
| `tlsHandshakeTimeout` | 10 s | Negotiation when a TLS configuration is supplied |
| `shutdownTimeout` | 5 s | Finishing active exchanges after shutdown starts |

The server enforces `maxBodyBytes` on incoming payloads and on each content decoder’s output.
A handler can set a smaller collection limit on the request body with `readBytes(limit: ...)`, `readJson(limit: ...)`
or `readUrlEncodedForm(limit: ...)`. Exceeding that limit raises `OverflowException`.

The rate counts transport bytes while waiting for input.
It starts with one second of allowance. Each received byte restores its share of a second at the configured rate,
up to one second in total. Handler pauses use no allowance. Exhausting it produces 408.
Once response headers have been sent, a read failure closes the connection.

#### Slow readers

If a response write exceeds `writeTimeout`, the server closes the connection. On TCP, including HTTPS,
it uses [ext-sockets](https://www.php.net/book.sockets) when available to request a reset and discard queued
output. The client can still receive part of the response. An idle timeout after a completed write closes normally.

When a client reads slowly, the kernel can accept the entire response before the client receives it.
Once all writes have completed, `writeTimeout` no longer applies. If container memory grows while PHP memory
stays flat, check `sock` in the server's [cgroup v2](https://docs.kernel.org/admin-guide/cgroup-v2.html)
`memory.stat` for the size of the network buffers.

If those buffers account for the growth, try `--sysctl net.ipv4.tcp_notsent_lowat=16384` with
[`docker run`](https://docs.docker.com/reference/cli/docker/container/run/#sysctl) in an isolated network namespace.
This [Linux setting](https://docs.kernel.org/networking/ip-sysctl.html) affects all TCP sockets in that namespace
that use the default threshold. Writes can wait sooner and keep response data in PHP longer.
The queue can exceed 16 KiB. Compare total memory and throughput under your usual network conditions.

### TLS and request expectations

Pass a `Thesis\Net\ServerTls` configuration through the `tls` argument of `Config` to enable HTTPS.
The TLS handshake runs in the task for the accepted socket. The handler can inspect the negotiated details
through `$request->tls`. Use `http/1.1` when configuring ALPN for this server.

For HTTP/1.1 uploads with `Expect: 100-continue`, a handler can reject a request from its headers or read
its body. A body read sends the interim response if the client is waiting. A successful streaming response
can also consume the request body later. The server sends Continue before that response starts. A known length above the
configured limit gets 413 before the server accepts the upload. An unsupported expectation gets 417.

The server implements HTTP message exchanges. Protocol switching, CONNECT tunnels and HTTP/2 are outside
this proof of concept.

## HTTP/1 parsing

The server adds `Date` to final responses when the handler omits it. Pass a PSR-20 clock to `Server` with
the `clock` argument to supply the response time. The default is `Thesis\Time\WallClock`.
The server chooses the response framing from the body and trailers.
Eligible `HEAD` and `304` responses preserve an explicit `Content-Length` as representation metadata.
The server sends only the headers for HEAD and closes the response body without reading it.
An ordinary GET handler can return its usual body for HEAD, including a stream.

The server rejects malformed request heads and closes the connection. Examples include:

- a line that ends with a bare `\n` or contains a bare `\r`, a folded line, a space before the colon of a field;
- a name that is not a token, a control character in a value;
- `Content-Length` together with `Transfer-Encoding`; a `Content-Length` that is repeated, is a list (`5, 5`),
  has a sign or an embedded space, or has more than 18 digits;
- a transfer coding list other than one `chunked` element, and any transfer coding in HTTP/1.0.
  The parser ignores empty list elements and rejects unsupported codings such as `gzip, chunked`;
- an HTTP/1.1 request without `Host` or with two, a `Host` that is not a host with an optional port;
- a target that is none of these: an RFC 3986 path, an `http` or `https` URI, `*` for `OPTIONS`, a host
  and a port for `CONNECT`; a target with a fragment or user info;
- more than 100 fields.

For a request-target starting with a slash, the parser percent-encodes `[ ] \ ^ `` ` `` { | }` in the path or query.
Browsers send these bytes unescaped (`?filter[name]=x`), and an RFC 3986 URI cannot hold them.

The fields that belong to the connection, and the fields that `Connection` names, are removed from the headers:
they are meant for this hop only, and a proxy must not forward them.
