<!-- #region title -->
# Thesis HTTP
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/http/php)](https://packagist.org/packages/thesis/http)
[![Release](https://img.shields.io/github/v/release/thesis-php/http)](https://github.com/thesis-php/http/releases)
[![License](https://img.shields.io/packagist/l/thesis/http)](https://github.com/thesis-php/http/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=http)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/http/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dhttp)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=http)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/http`](https://github.com/thesis-php/thesis/tree/main/packages/http).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Install with `composer require thesis/http` on 64-bit PHP 8.6+.

## Messages

Handlers receive a `Request` and return a `Response`. Use `withHeaders()` and `withBody()` to derive a copy of either message.

`$request->query` is a PHP array parsed on first access with `parse_str()`.
For `?tag[]=a&tag[]=b`, `$request->query['tag']` is `['a', 'b']`. For `?tag=a&tag=b`, it is `'b'`.
Use `$request->uri->getRawQuery()` for the original query string.

The streaming contract is `Thesis\Http\Body`. Import `StringBody`, `FileBody`, `IterableBody`, `StreamingBody`
and `ReplayableBody` from the `Thesis\Http\Body` namespace.

Message constructors, `withHeaders()` and `StringBody` trailers accept a `Headers` object or an array
mapping each field name to a string or list of strings.

Requests and responses default to `Thesis\Http\EMPTY_BODY`, a reusable empty body with empty trailers.
Pass a string or an unread body to supply a payload. Give the message exclusive access until
`takeBody()` transfers the reader to its caller. Dropping the last message copy closes an unclaimed body. A second call through any metadata copy raises
`LogicException`. Use `withBody()` to supply a replacement.

Use `$body->discard()` to consume the remaining bytes and return the final trailer fields, even after a partial read.
Read incrementally or call `readAll()` for the whole payload (8 MiB by default). Pass `limit:` to choose a byte limit.
Overflow and read failures close the body. After any bytes have been consumed,
collecting the whole body raises `LogicException`. Close the reader to release its resources.
Supply ready trailer fields with `new StringBody($bytes, $trailers)`. A streaming body can determine
its fields while reading. Calling `trailers()` while fields are still pending raises `LogicException`.

For server-sent events, pass an iterable of formatted SSE chunks or a closure returning a generator to
`Response::eventStream()`. It sets `Content-Type: text/event-stream` and `Cache-Control: no-cache`
and streams the chunks through `IterableBody`. The constructor calls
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
For a local file, use `Response::html(new FileBody($path))` with `Thesis\Http\Body\FileBody`.
The body opens the file and gets its size from the same handle. Both constructors default to status 200.
Use `withAddedHeaders()` to append field lines to the response, or `withHeader()` to replace its `Content-Type`.

```php
$value = $request->takeJson(associative: false, limit: 64 * 1024);
return Response::json($value);
```

For an `application/x-www-form-urlencoded` request, call `$request->takeUrlEncodedForm()` after checking
the media type in your handler. It takes the body once and returns an array with the same field rules as
`$request->query`. Pass `limit:` to change the byte limit (8 MiB by default).
Exceeding the byte limit or PHP's input limits throws `OverflowException`. If the server locks `display_errors` on,
form decoding throws `RuntimeException` because PHP silently drops fields over its nesting limit.

Use `$request->takeMultipartForm()` to take a multipart/form-data body once and stream its `Thesis\Http\Server\MultipartPart` objects in
wire order. Names are literal and may repeat. Each part is a reader with a field name, an optional
client-supplied filename and an optional content type. Finish using the part before advancing.
The next iteration skips any unread bytes. Closing an unfinished part abandons the form.

```php
foreach ($request->takeMultipartForm() as $part) {
    if ($part->name === 'title') {
        $title = $part->readAll(limit: 4096);
    } elseif ($part->name === 'attachment') {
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

Use `$response->withJson($value)` to copy a message with a new JSON body
and set its `Content-Type` to `application/json`. Pass encoding options as `flags:` and the maximum nesting level as `depth:` (default 512).
Encoding failures throw `JsonException` unless `JSON_PARTIAL_OUTPUT_ON_ERROR` requests partial output.

On requests and responses, `takeJson()` takes the body once, even when decoding fails.
It uses the same default limit as `readAll()`.
If you need trailers, use `takeBody()`, read the body to the end, then call `trailers()` on it.
JSON objects decode to associative arrays by default. Pass `associative: false` for `stdClass`.
`takeJson()` adds `JSON_THROW_ON_ERROR` to the supplied flags, so decoding failures throw `JsonException`.

## Cookies

Read the first value with `$request->cookies->get('theme')` or every value in arrival order with
`$request->cookies->all('theme')`. Names are case-sensitive. A missing cookie returns null or an empty list.
Use `$request->cookies->has('theme')` to check whether the cookie is present, even if its value is empty.
Values retain their original encoding, including plus signs and percent escapes.

~~~php
return Response::seeOther('/settings')->withAddedCookie(new SetCookie('theme', 'dark'));

// To delete it on a later request:
return Response::seeOther('/settings')->withAddedCookie(SetCookie::expire('theme'));
~~~

Defaults are `Path=/`, the current host, `Secure`, `HttpOnly` and `SameSite=Lax`. A cookie lasts for the
browser session unless you pass a `Time\Duration` as `maxAge`. Positive fractions round up to a whole
second. To expire a cookie, use the same path and domain you used to set it. For plain HTTP pass
`secure: false` when setting and expiring it. Pass `httpOnly: false` for access from JavaScript.
SetCookie accepts wire-format values. Encode application values containing spaces or other
unsupported bytes before passing them to the constructor.

## `Headers`

`Headers` is immutable. It treats names as case-insensitive and can store several lines under the same name.

```php
$headers = new Headers([
    'Accept' => ['text/html', 'application/json;q=0.9'],
    'User-Agent' => 'thesis',
]);

$headers->has('accept');          // true
$headers->get('ACCEPT');          // 'text/html, application/json;q=0.9'
$headers->all('accept');          // ['text/html', 'application/json;q=0.9']
$headers->get('cookie');          // null

$headers = $headers
    ->with('accept', 'text/plain')           // replaces the lines of the field
    ->withAdded('set-cookie', 'a=1')         // adds a line
    ->withAdded('set-cookie', 'b=2')
    ->without('user-agent');

foreach ($headers as $name => $lines) {
    // 'accept' => ['text/plain'], 'set-cookie' => ['a=1', 'b=2']
}
```

- `withVary('Origin', 'Accept-Encoding')` adds missing names across all Vary lines, ignoring case.
  A wildcard covers every field.
- Names are stored in lowercase, as HTTP/2 requires.
- `get()` joins the lines of a field with a comma, as RFC 9110 defines. `set-cookie` is the exception:
  its lines cannot be joined, use `all()`.
- `Headers` throws `\ValueError` if a name is invalid or a value contains a forbidden control character.
  So user input with `\r\n` in it cannot add a line to a message (response splitting). Spaces and tabs
  around a value are trimmed.

## Server

Serve HTTP/1 requests on one or more TCP or Unix listeners. Each connection runs in its own task.
Requests on the same connection run in order. The handler receives a `Thesis\Http\Server\Request`
and a `Thesis\Http\Server\Context` shared by all requests to the server. The request exposes the accepted socket’s
`localAddress`, `remoteAddress` and negotiated `tls`. The handler returns a `Thesis\Http\Server\Response`.
`Thesis\Http\Server` defines two PHPStan types for this signature. The server constructor accepts
`Handler` and stores the resulting closure as `HandlerClosure`. Import the latter with
`@phpstan-import-type HandlerClosure from \Thesis\Http\Server`.

### Routing

Build a `Router` once and pass it directly to `Server`. The constructor accepts an iterable of routes. Pass one method, a non-empty list of methods, or `null` to each `Route`. Named constructors such as `Route::get()` and `Route::post()` cover every method in `Method`.
Use `Route::any()` for the fallback. Each route handler receives the request
and the server context. Inside the route handler and its middleware, `$request->attribute(ROUTE_MATCH)` returns the active match.
Use `routeParam($request, $name)` to read one decoded parameter. It returns null when the parameter is absent or the request has no active match.
The router passes a copy with the match attached. Later copies inherit it. Read the selected method from `$match->method` and the registered pattern from `$match->route->pattern`.
`param($name)` returns a decoded parameter or null, and `$match->params` contains all parameters.

```php
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Router;
use Thesis\Http\Server;
use function Thesis\Http\Server\Router\routeParam;

$router = new Router([
    Route::get('/users/me', static fn() => new Response(body: 'Current user')),
    Route::get('/users/{id}', static fn($request) => new Response(body: routeParam($request, 'id') ?? '')),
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
and a method mismatch returns `MethodNotAllowed` (405) with the list of method strings in `$allowedMethods`. Dispatch checks the method after selecting the complete path.
An explicit HEAD wins over the GET fallback. A route with `methods: null` handles any remaining method
for the selected path and reports the request's method in `RouteMatch`. Only one such route may occupy a path shape.
For example, `Route::any('/storage/{path+}', $proxy)` forwards custom methods such as PROPFIND.
A more specific path still owns its 405. A method mismatch yields 405 with Allow.
The context's error handler handles unknown paths (404). To serve files on remaining paths, register a GET route for `/{path*}`.

Matching uses the raw URI path. Dot segments, plus signs and trailing slashes keep their meaning.
End a pattern with `[/]` to accept one optional slash. For example, `/docs[/]` matches both `/docs` and `/docs/`.
A remainder must end its pattern and captures trailing slashes itself.
An absolute URI with an empty path matches `/`. The special targets `OPTIONS *` and authority-form `CONNECT` have no route path.
The router answers the former with 204 and the latter with 501.
Percent escapes are decoded once. An invalid escape, an encoded slash or a NUL yields 400.
For example, `/users/a%252Fb` passes `a%2Fb` to the handler.

The default `Server\ErrorHandler\HtmlErrorHandler` returns an HTML page for routing errors and server-generated
500 responses. For an API, pass `errorHandler: new Server\ErrorHandler\JsonErrorHandler()` to the server.
It returns [RFC 9457 Problem Details](https://www.rfc-editor.org/rfc/rfc9457.html) with
`Content-Type: application/problem+json`. For example, a missing route produces
`{"status":404,"title":"Not Found"}`. The handler omits `title` when the reason phrase is unknown.

Pass an optional `Server\ErrorHandler` to the server to customize routing errors and 500 responses:

```php
$errorHandler = new class implements \Thesis\Http\Server\ErrorHandler {
    public function handleError(int $status, \Thesis\Http\Server\Request $request): \Thesis\Http\Server\Response
    {
        return new \Thesis\Http\Server\Response($status, body: "Request failed ($status)");
    }
};

$server = new Server(new Config(8080), new Router($routes), errorHandler: $errorHandler);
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

Install ext-zlib to use the Gzip and Deflate codecs. Enable request decoding on the routes that accept compressed uploads.
The following pipeline negotiates response compression for the whole router, including errors returned by the upload route.

```php
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Server\Middleware\DecodeRequest;
use Thesis\Http\Server\Middleware\EncodeResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Router;
use Thesis\Http\Server\Router\Route;

$gzip = new Gzip();
$router = new Router([
    Route::post('/import', Pipeline::wrap($import, [new DecodeRequest([$gzip], maxDecodedBytes: 8 * 1024 * 1024)])),
]);
$handler = Pipeline::wrap($router, [new EncodeResponse([$gzip])]);
```

`DecodeRequest` streams a request with `Content-Encoding: gzip` to the handler as it reads.
The handler can use `takeJson()` as usual. Its request keeps the content type and drops the coding,
compressed length and digests of the encoded bytes. The decoder forwards other trailers after the stream ends.
Plain requests pass through. The middleware validates the whole coding list before taking the body, then decodes in
reverse order. An unknown coding or a chain longer than `maxLayers` (4 by default) returns 415 with the configured
names in `Accept-Encoding`. Each decoder enforces the byte limit on its own output.
Invalid or incomplete gzip encountered by the handler returns 400. Decoded bytes above `maxDecodedBytes`
(8 MiB by default) return 413, including during incremental reads. A handler that needs to validate an upload
before reporting success must read to the end. A read failure while streaming an already committed response closes the connection.

`EncodeResponse` uses the request’s `Accept-Encoding` to select a response encoding. It streams the compressed
body, sets `Content-Encoding` to the selected coding and removes the original length. Compression weakens strong ETags and removes
digests of the original bytes. The middleware adds `Accept-Encoding` to `Vary` on eligible responses, including
when the client receives the original body. To enable both directions on every route, wrap the handler with
`[new EncodeResponse([$gzip]), new DecodeRequest([$gzip])]`.

Supply implementations of `Thesis\Http\ContentDecoder` and `Thesis\Http\ContentEncoder` independently.
Each declares a non-empty list of lowercase HTTP tokens in `$names` and wraps a `Body` through `decode($body, $maxDecodedBytes)`
or `encode($body)`. The first name is sent in response headers. All names are accepted case-insensitively.
For example, `Gzip` declares `['gzip', 'x-gzip']` and sends `gzip`. Keep per-stream state on the returned body. Response negotiation uses the client’s weights
and breaks ties between encoders in registration order. To also accept HTTP `deflate`, pass `[$gzip, new Thesis\Http\ContentCoding\Deflate()]` to
`DecodeRequest` or `EncodeResponse`. Deflate uses a single zlib-wrapped stream, including its checksum.

The first middleware receives the request first and the response last.
Each layer receives `handle(Request $request, Context $context, callable $next)`. It can use
`$context->errorHandler->handleError(403, $request)` to format an error with the server’s configured error handler.
Server middleware can return a response directly or call `$next()`. After that call returns or throws,
the middleware can call `$next()` again while its own `handle()` is running. Overlapping calls to the
same `$next` and calls after its `handle()` has returned or thrown raise a `LogicException`.

Each call starts at the same next layer. Pass a copy to `$next($request)` to change the message downstream.
`$next()` forwards the request received by this layer. Copies made with `withHeaders()` or `withAttribute()`
share the original body handoff. `withBody()` gives the copy its own handoff. When wrapping a stream,
take the source body once and update any headers that describe the transformed bytes.
Use the same `Server\Attribute<T>` object to write a typed value with `withAttribute()` and read it with `attribute()`.
The server streams incoming bodies and the pipeline does not buffer them for replay. Once a layer calls
`takeBody()`, another call on the same request throws a `LogicException`, even if the reader consumed
no bytes. A `ReplayableBody` lets its owner open another reader, but the request still hands off its body only once.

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

Call `$server->stop()` outside request handlers to stop accepting clients and wait for shutdown.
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

When the handler leaves the request body unread, the server finishes writing its response and closes the
connection. An echo or another streaming response may still read the request body after the handler returns.
A fixed-length request is complete when its final payload byte is read. A chunked request is complete when
the decoder has consumed the terminating chunk and all its trailers.

### Server events

The server uses an empty dispatcher by default. Pass a `Thesis\Dispatcher` as the named `dispatcher` argument to observe events.
Subscribe by the event class in `Thesis\Http\Server\Event`. Listeners run synchronously in the emitting task. Handlers and middleware can publish their own events to the same dispatcher with `$context->dispatcher->dispatch($event)`.

| Event | When the server dispatches it |
| --- | --- |
| `ServerStarted` | The listener is ready, with its bound address and whether TLS is enabled. |
| `ServerStopping` | The listener has closed and graceful shutdown starts, with the number of open connections and the shutdown timeout. |
| `ServerStopped` | The serving group and its connection tasks have finished. Includes the number of open connections forced closed at the shutdown deadline. |
| `ConnectionAccepted`, `ConnectionClosed` | A connection task starts or releases its socket. Both carry the local and remote addresses. |
| `RequestHeadRejected` | The parser rejected the head, before the server attempts the error response. Carries the status and parser diagnostic. |
| `RequestStarted` | The server accepted a parsed request head. Carries the request, including when the server will reject its size or expectation. |
| `RouteMatched` | The router is about to invoke a matched handler. Carries the request and the match, including the selected route method. |
| `RequestEnded` | Processing of a parsed request ended, including cancellation and failed writes. Carries the response selected for writing and the intended final status when available, whether the whole response was written, and elapsed time since the parsed head. |
| `TlsHandshakeFailed`, `ConnectionHandlingFailed` | An exception escaped TLS negotiation or HTTP processing. A listener can accept both with the union type `TlsHandshakeFailed\|ConnectionHandlingFailed`. Each carries the original exception and the connection addresses. |

Request events begin once the server has parsed the head and assigned the request ID. If a custom ID generator throws,
the connection closes before either request event. A malformed request head never starts an exchange. A handler exception followed by a successful 500 write produces
both a finished request and a server error. A handler that returns a 500 produces only the normal request events.
The server dispatches `RequestEnded` directly when processing leaves the exchange, including on cancellation.
Read `$event->response?->headers` for application response headers. The writer has already taken the body.
A failed write can leave `responseWritten` false with a response present. Cancellation before response selection leaves it null.
The three request events expose the request as `$event->request`. Use the identity of `$event->request->id` to correlate events,
including concurrent requests to the same URI. Cast the ID to a string for logs or a response header.
By default, the server uses `FromHeader` to accept a single `X-Request-Id` of 1 to 128 ASCII letters, digits or
characters from `._:/-`. A missing, repeated or invalid value uses the fallback generator. It draws 8 random bytes
at server startup and appends a decimal counter starting at 1 to the 16-digit hexadecimal prefix.
A client can repeat an accepted ID across requests. To rely on IDs assigned by a proxy, configure it to overwrite the header.

Import `FromHeader` and `Sequential` from `Thesis\Http\Server\RequestIdGenerator` to configure `Server`.
Pass `requestIdGenerator: new FromHeader(name: 'X-Correlation-Id', fallback: new Sequential('worker-'))`
to choose the header and fallback. To always generate IDs locally, pass `requestIdGenerator: Sequential::withRandomPrefix()`.
Use `prefixBytes:` to change the random prefix length.
When constructing a request directly, pass its string ID, for example `new Request('test-42', 'GET', '/')`.
Each new request owns a distinct ID object even when the strings match. Calling `takeBody()` in a listener
claims the body for that listener. For an early 413 or 417 the server exposes the parsed headers and an empty body.

To return the assigned ID to clients, place this middleware first in the pipeline:

```php
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Middleware\AddRequestIdToResponse;

$handler = Pipeline::wrap($handler, [new AddRequestIdToResponse()]);
```

It replaces X-Request-Id on responses returned by the handler or inner middleware, including routing errors.
Custom generators used with this middleware must produce valid header values without leading or trailing spaces or tabs.
Pass a name to choose another response header. Protocol rejections and the server-generated 500 bypass the pipeline.

### Server logging

Pass a PSR-3 logger to `Server\Log`. It logs startup and shutdown at info, HTTP failures at error,
and TLS failures and rejected request heads at debug. The TCP startup message includes a URL with the bound port.
Wildcard listeners use a loopback URL and keep the bound address in the log context.

Register `Server\AccessLog` to log requests. Each `RequestStarted` produces a debug record with its
`request_id`, method and path.
The info record at completion adds the status, write outcome and duration in milliseconds. Both records omit the query string.

```php
use Thesis\Dispatcher;
use Thesis\Http\Server;
use Thesis\Http\Server\AccessLog;
use Thesis\Http\Server\Log;

$server = new Server($config, $handler, dispatcher: new Dispatcher([new Log($logger), new AccessLog($logger)]));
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
| `bodyIdleTimeout` | 30 s | A transport read while receiving the request body |
| `writeTimeout` | 30 s | A transport write |
| `tlsHandshakeTimeout` | 10 s | Negotiation when a TLS configuration is supplied |
| `shutdownTimeout` | 5 s | Finishing active exchanges after shutdown starts |

Use `LimitRequestBody` on an individual route to limit the bytes available to its handler.
For example, this route accepts up to 256 KiB of plain or gzip-decoded JSON:

```php
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Server\Middleware\DecodeRequest;
use Thesis\Http\Server\Middleware\LimitRequestBody;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Router\Route;

$route = Route::post('/events', Pipeline::wrap($events, [
    new DecodeRequest([new Gzip()]),
    new LimitRequestBody(maxBytes: 256 * 1024),
]));
```

If the body size is known and exceeds the limit, the middleware returns 413 before calling the handler.
For an unknown size it checks bytes as the handler reads or discards them. Read to EOF before reporting
success when the whole upload must fit. If a streaming response reads the request after its headers have been
sent, exceeding the limit closes the connection. Place the limit after `DecodeRequest` to count decoded bytes.
The server-wide `maxBodyBytes` still applies to the incoming payload.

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
