# Server messages

## Request identity and URI

- `Request` initializes either its ID or its generator. The first read of a generated ID caches it for all observers.
  `WithRandomPrefix` generates its prefix on first use per instance. Only calls to `Sequential` advance its counter.
  Reject an invalid incoming ID as a whole because removing bytes could merge unrelated IDs.
- The request carries the socket addresses, TLS and resolved client IP.
- Use `Uri\Rfc3986\Uri` because HTTP is defined in terms of RFC 3986. Routers, proxies and request signatures
  need the path and query as sent (`getRawPath()`, `getRawQuery()`). It can represent an HTTP/1.0 request
  without `Host`, `OPTIONS *` as an empty path and `CONNECT` as `//host:port`.
  The [request parser](http1.md#request-targets) must escape some bytes that browsers send unescaped.
  `Uri\WhatWg\Url` drops tabs and new lines (`/a\tb` becomes `/ab`), removes dot segments, turns `\` into `/`,
  changes the host and requires a scheme and a host.
- A request parses its query with PHP’s `parse_str()` on first access. Read the raw query from the URI.

## Reading the body and parsing forms

- `Request::$body` exposes the sealed `RequestBody` interface. Create the empty body on first access.
  Share the request's immutable headers and look up `Content-Type` only for multipart forms.
  See [request body allocation](../performance.md#request-body-allocation) for the cost of both choices.
  Keep the implementation in `Request::$requestBody` as described in [php-objects.md](../../../agents/php-objects.md).
- Reading, draining, obtaining an iterator, `takeReader()` and `Request::echo()` share one claim. Failure keeps it.
  Return the iterator directly. A `yield` in `getIterator()` would delay the claim until iteration starts.
  Calling `trailers()` never claims or advances the body. After `takeReader()` only the reader has the trailers.
- URL-encoded forms share the request body handoff. A PHP input limit must fail the whole form because
  partial fields could change its meaning.
  With `display_errors` enabled, PHP drops fields over `max_input_nesting_level` without raising a warning.
- Multipart parts share one reader. Advancing the iterator drains the current part before reading the next header.
  After the closing boundary, consume the epilogue through EOF and save trailers before closing the reader.
- `BodyReader` reads incrementally. Whole-body collection limits payload bytes after decoding (8 MiB by default).
  When an active collection fails or is cancelled, close the reader to release its resources.
  A competing read leaves the owner alone.
- Keep reading and form parsing on `RequestBody` so handlers can pass the body alone to a parser.
  Expose `isClaimed` so middleware and the router can check whether they can still read the body.
  Expose `takeReader()` so a parser can use the decoded stream directly. The exchange and `Request::echo()`
  take the reader through the same interface.

## Response copies and ownership

- Messages share `EMPTY_BODY` for an empty payload without trailers. Each message still owns its body handoff.
- A handler can copy an outgoing response to change its status, headers or body.
  All metadata copies of a response share one body handoff. A replacement body has its own handoff.
  Dropping the last copy closes an unclaimed body. After handoff the recipient owns its cleanup.
  Replacing the response payload replaces its trailers as well.
- Rejected: passing raw response strings to the HTTP/1 writer through `takePayload()`.
  Avoiding one `BodyReader\Bytes` allocation per short response improved throughput in the HTTP Arena baseline,
  but required separate string and reader paths for framing, writing and cleanup.
  Keep one `BodyReader` path in the server.
  See [the measurements](../performance.md#http-arena-h1-baseline).
- `Request` owns its incoming body. `Response` shares one `PendingBody` with its metadata copies.
  Rejected: binding two body properties by reference and creating the owner on the first clone.
  This split cleanup between two destructors and made ownership depend on PHP preserving the reference across a clone.
  Bypassing both owners in a chunked POST probe saved 6.42% CPU at the paired median, but the probe
  omitted shared ownership. The version that preserved it has no measured gain.

## Interoperability

- Rejected: PSR-7 as the shared message contract. `StreamInterface` permits sequential reads, but an arbitrary
  implementation can block the event loop. PSR-7 has no standard access to trailers, which can arrive at EOF.
  It requires preserving header name case, while `Headers` stores lowercase names. Interoperability belongs in adapters
  at the application boundary, where the adapter can define which streams and message fields it supports.
