# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

The HTTP messages, server and HTTP/1 codec ship together as `thesis/http`.

### Removed

- Remove the shared `Message` class.

### Changed

- Import `TcpEndpoint`, `UnixEndpoint` and `TrustedProxy` from `Thesis\Http\Server\Config`.

- Import route definitions, match results and the ROUTE_MATCH context key from `Thesis\Http\Server\Router`.

- Import the server request, response and multipart form types from `Thesis\Http\Server`.

- Move socket addresses, TLS and client IP from the server context to the request. Share the server services across all listeners.

- Name the server, listener, accept, connection and socket deadline tasks in async traces.

- Run the HTTP server on `thesis/async`. Pass a `Thesis\Async\Group` to `Server::start()`.

- Server handlers receive a non-cloneable `Server\Request` with read-only metadata.
  `$request->query` returns a PHP array parsed with `parse_str()` on first access.

### Fixed

- Return 400 as soon as a chunk size or trailer line ends with a bare LF.

- Add Date to final HTTP/1 responses, distinguish malformed request framing from unsupported transfer codings,
  and report a method that exhausts the request head limit as 501.

- Return 204 for server-wide OPTIONS and 501 for CONNECT.

### Added

- Accept a request ID string or a lazy generator on each request and include it in both access log records.
  Add `AddRequestIdToResponse` to send the same ID in a configurable response header.

- Append field lines from an array or another header collection with `Headers::withAddedHeaders()`.

- Implement streaming bodies with `Thesis\Http\BodyReader`, or use `Body\InMemory`, `Body\File` and `Body\Chunks`.
- Read or iterate over the decoded payload once through `$request->body`. Use `$request->body->trailers()` for final fields.
- Set the minimum incoming transport rate with `Config::$minBodyBytesPerSecond`.

- Add `Headers::withVary()` to merge field names when composing middleware.

- Send HTTP requests with `Client`, constructor middleware, pooled connections and streamed uploads and responses.

- Add `Server\Middleware\Cors` middleware for a router or individual handler, with credentials, exposed response headers
  and a configurable preflight cache lifetime.

- Stream multipart form fields and file uploads with `RequestBody::readMultipartForm()`.

- Trust one reverse proxy per TCP endpoint for the client IP and external request scheme.

- Read request cookies through `$request->cookies` and append `Set-Cookie` fields with `Response::withAddedCookie()`.

- Stream responses from an iterable of strings or a generator factory with `Chunks`. Generators can return trailer fields.
  Use `Response::eventStream()` to stream formatted server-sent events with `Cache-Control: no-cache`.

- Accept a PSR-20 clock in `Server` to set the time used for the HTTP Date header.

- Stream the request body and its trailers back to the caller with `Request::echo()`.

- Stream a local file as a request or response body with `new File($path)`.
- Serve directories with `StaticFiles::mount()` and file aliases with `StaticFiles::mountFile()`,
  with conditional requests, streamed multipart ranges, index files and configurable caching.

- Support installations without ext-zlib. The Gzip and Deflate codecs use this optional extension.

- Add status constants and reason phrases for 205 Reset Content and 300 Multiple Choices.

- Register independent `ContentDecoder` and `ContentEncoder` implementations with the server middleware. The first token in `$names` is canonical. Later tokens are aliases. `ContentCoding\Gzip` implements both contracts and accepts `gzip` and `x-gzip`.

- Add `ContentCoding\Deflate` for streaming zlib-wrapped HTTP deflate requests and responses.

- Accept gzip and deflate uploads by default when ext-zlib is available. Pass `decoders` to `Server` to override the list.

- Negotiate streaming gzip compression with the server middleware `Server\Middleware\EncodeResponse`.

- Supply headers and string body trailers as arrays, request URIs as strings, and queries as encoded strings or parameter arrays.
- Append field lines with `Response::withAddedHeaders()`.
- Redirect with `Response::movedPermanently()` (301), `Response::found()` (302), `Response::seeOther()` (303),
  `Response::temporaryRedirect()` (307) or `Response::permanentRedirect()` (308).
- Create JSON and HTML responses using `Response::json()` and `Response::html()`.
- Decode URL-encoded request bodies with `RequestBody::readUrlEncodedForm()`. Exceeding PHP's field count or nesting limit throws `OverflowException`.

- Decode request JSON with `RequestBody::readJson()`. It enables `JSON_THROW_ON_ERROR` with any supplied flags.

- Use `Router::$list` to read the original routes in registration order.
- Cancel the active server exchange when the peer disconnects after sending the request body.

- Subscribe to server events with `Server\Log` and request events with `Server\AccessLog`. The access log records arrival at debug and completion at info.
- Observe server, connection, request and routing events through a dispatcher in place of the server error callback.
  A failing connection subscriber leaves other connections serving. A failure while reporting it goes to PHP’s error log.
  RequestStarted, RouteMatched and RequestEnded carry the request object. The server emits RequestEnded with the selected response when available, duration, status and response write outcome.
  Handlers and middleware can publish application events through `Context::$dispatcher`.

- Server middleware receives the server context as the second argument of `handle()`, before `$pipeline`.
- Format routing errors and server-generated 500 responses with `Server\ErrorHandler\HtmlErrorHandler` by default
  or select `Server\ErrorHandler\JsonErrorHandler` for RFC 9457 Problem Details.
- Customize routing errors and server-generated 500 responses with `Server\ErrorHandler`.
  Access it through `Context::$errorHandler`. Creating a context requires both the error handler and the dispatcher.
- Define typed defaults with `ContextKey`, check explicit bindings with `Context::has()` and pass a derived context to downstream middleware with `$pipeline->proceed($context)`.
- Read the active route in handlers and middleware with `$context->get(ROUTE_MATCH)` or a single parameter with `$context->get(ROUTE_MATCH)?->param($name)`.
- Serve HEAD with a GET handler. The server suppresses the response body and preserves representation headers.
- Create routes with named constructors for each standard HTTP method and `Route::any()` for a fallback.
  Use `pattern:` for the path template and read it from `Route::$pattern`.
- Register one or more methods per route or pass `methods: null` to accept any remaining method on that path. Route requests by method and path with brace parameters, optional suffixes, remainders, constraints, defaults and compound segments.
  Inspect the selected route and match or the failure reason (including allowed methods for 405) with `Router::match()` and accept an optional trailing slash with `[/]`. Dispatch supports HEAD fallback and 405 with Allow.
- Copies of `Response` share a single `takeBody()` handoff.
- Forwarding a message preserves the reader and its final trailer fields.
- Share immutable headers, HTTP methods and status codes across roles.
- Read streaming bodies incrementally or collect a whole unread payload. Replayable bodies can open independent readers.
- Intercept server exchanges with `Server\Middleware`.
  Pass an iterable to `Server\Middleware\Pipeline::wrap()` to run ordered middleware and retry after the next handler returns or throws.
- Serve multiple TCP or Unix endpoints with one `Server`, with TLS and connection limits per endpoint.
  Start listening with `Server::start($group)` and wait for active exchanges with `stop()`.
- Serve TCP and Unix connections concurrently with a bounded number of open sockets.
- Stream HTTP/1 requests and responses with fixed-length and chunked bodies, trailers and keep-alive.
  Set `maxRequestsPerConnection` to limit keep-alive reuse.
- Bound request sizes and connection I/O waits. Stop accepting connections and give active exchanges time to finish.
- Preserve `Content-Length` as representation metadata for eligible `HEAD` and `304` responses.
