# thesis/http-server

Before HTTP/1 performance work, read [performance.md](performance.md) for measurements and rejected changes.

Prioritize HTTP/1.1 keep-alive clients with one outstanding request per connection (depth 1).
Measure GET and POST over TCP with concurrent clients. Compare CPU per response, throughput and p99.
Use deep pipelines as a stress test. When changing scheduling, also measure the depth-one clients
separately under mixed load: total throughput can rise while those clients wait longer.

The server and its messages live here. The client and its messages live in `thesis/http-client`.
Cookie field types, headers, body readers and shared HTTP/1 codecs stay in `thesis/http`.

The shared body interface is `Thesis\Http\BodyReader`. Its implementations and specialized contracts live in
`Thesis\Http\Body`.

The router entry point is `Server\Router`. Its route definitions, match results and public context key live in the
`Server\Router` namespace, and its routing tree is internal to that namespace.

Shared header syntax lives in `Thesis\Http\Internal`. File bodies and static responses share the open file
and reader in `Body\Internal`. Cache entries, byte ranges and preconditions belong to `Server\StaticFiles\Internal`.

## Invariants

- Request initializes either its ID or its generator. The first read of a generated ID caches it for all observers.
  RandomPrefixed generates its prefix on first use per instance. Only calls to Sequential advance its counter.
  Reject an invalid incoming ID as a whole because removing bytes could merge unrelated IDs.

- Cors wraps any handler. For a route-specific policy, register OPTIONS on the same path so preflights reach it.

- The base Context shares the server’s error handler and dispatcher.
  Context::with() binds a value by key identity in a derived context. The caller keeps the key alive
  while any context holds its binding. Context::get() returns the key’s default when absent.
  Context::has() reports explicit bindings, including null. ContextKey<T> is invariant because with()
  accepts values of T and get() returns them.
  The request carries the socket addresses, TLS and resolved client IP.
- Server middleware delegates with `$pipeline->proceed()`. It can call again after the previous call returns or throws.
  Each call passes the original request and defaults to the context received by that layer. Reject overlapping
  calls to the same continuation and expire it when its own `handle()` exits. A public `Server\Middleware\Pipeline`
  wraps any handler and keeps delegation state local to each middleware invocation. Rejected: passing one mutable
  cursor to every layer. If an inner layer returns early, a second call from the outer layer could skip it.
- `Server\Middleware\Pipeline::wrap()` returns the original callable for an empty iterable. Collect middleware once in
  iteration order, including values with repeated keys.
- Allocate one continuation per middleware invocation.
  Comparing `9ffb998` with the initial `Next` in `d30cffb`, Tally on PHP 8.6 aarch64 measured 0 B of extra peak
  memory instead of 160 B for the empty pipeline. In ten alternating pairs with CLI OPcache off, its median
  dispatch time fell from 390 ns to 186 ns. Four layers over an in-memory HTTP/1 connection showed no clear time gain.
- Server retries preserve the request's body handoff. Keep incoming bodies streaming. Once a layer takes the body,
  calling that layer again cannot give it a fresh reader.
  Retry work that uses a decoded DTO after deserialization, where the caller can account for side effects.

- `Request::$body` exposes the sealed `RequestBody` interface. Create the empty body on first access.
  Share the request's immutable headers and look up `Content-Type` only for multipart forms.
  See [request body allocation](performance.md#request-body-allocation) for the cost of both choices.
  Keep the implementation in `Request::$requestBody` as described in [php-objects.md](../../agents/php-objects.md).
  Reading, draining, obtaining an iterator, `takeReader()` and `Request::echo()` share one claim. Failure keeps it.
  Return the iterator directly. A `yield` in `getIterator()` would delay the claim until iteration starts.
  Calling `trailers()` never claims or advances the body. After `takeReader()` only the reader has the trailers.
- URL-encoded forms share the request body handoff. A PHP input limit must fail the whole form because partial fields could change its meaning.
  With `display_errors` enabled, PHP drops fields over `max_input_nesting_level` without raising a warning.
- Multipart parts share one reader. Advancing the iterator drains the current part before reading the next header.
  After the closing boundary, consume the epilogue through EOF and save trailers before closing the reader.
- Messages share `EMPTY_BODY` for an empty payload without trailers. Each message still owns its body handoff.
- A request has one identity and one body handoff.
  A handler can copy an outgoing response to change its status, headers or body.
  All metadata copies of a response share one body handoff. A replacement body has its own handoff.
  Dropping the last copy closes an unclaimed body. After handoff the recipient owns its cleanup.
  Replacing the response payload replaces its trailers as well.
- BodyReader reads incrementally.
- Whole-body collection limits payload bytes after decoding (8 MiB by default). When an active collection
  fails or is cancelled, close the reader to release its resources. A competing read leaves the owner alone.
- A message carries the meaning of HTTP. Protocol version, reason phrase and framing belong to the codec.
  The codec uses the server message types. Messages use no codec types.
- An eligible HEAD or 304 response can carry `Content-Length` in its headers as representation metadata.
  The codec validates the field against the request method and response status.

## Decisions

- Keep reading and form parsing on `RequestBody` so handlers can pass the body alone to a parser.
  Expose `isClaimed` so middleware and the router can check whether they can still read the body.
  Expose `takeReader()` so a parser can use the decoded stream directly. The exchange and `Request::echo()`
  take the reader through the same interface.

- Rejected: passing raw response strings to the HTTP/1 writer through `takePayload()`.
  Avoiding one `InMemory` allocation per short response improved throughput in the HTTP Arena baseline,
  but required separate string and reader paths for framing, writing and cleanup. Keep one `BodyReader` path in the server.
  See [the measurements](performance.md#http-arena-h1-baseline).

- Request owns its incoming body. Response shares one `PendingBody` with its metadata copies. Rejected: binding two body
  properties by reference and creating the owner on the first clone. This split cleanup between two
  destructors and made ownership depend on PHP preserving the reference across a clone.
  Bypassing both owners in a chunked POST probe saved 6.42% CPU at the paired median, but the probe
  omitted shared ownership. The version that preserved it has no measured gain.

- **`Uri\Rfc3986\Uri`, not `Uri\WhatWg\Url`.** HTTP is defined in terms of RFC 3986. `Uri\Rfc3986\Uri` keeps
  the path and the query as they were sent (`getRawPath()`, `getRawQuery()`), which a router, a proxy
  and a request signature need. It also holds a reference without a host: an HTTP/1.0 request without `Host`,
  `OPTIONS *` as an empty path, `CONNECT` as `//host:port`. `Uri\WhatWg\Url` rewrites what it parses: it drops
  tabs and new lines (`/a\tb` becomes `/ab`), removes dot segments, turns `\` into `/`, changes the host,
  and it requires a scheme and a host. The price of RFC 3986 is the bytes that browsers send unescaped,
  see above.
- A request parses its query with PHP’s `parse_str()` on first access. Read the raw query from the URI.
- Rejected: PSR-7 as the shared message contract. `StreamInterface` permits sequential reads, but an arbitrary
  implementation can block the event loop. PSR-7 has no standard access to trailers, which can arrive at EOF.
  It requires preserving header name case, while `Headers` stores lowercase names. Interoperability belongs in adapters at the
  application boundary, where the adapter can define which streams and message fields it supports.

## Server

### Invariants that must not be broken

- A standalone `StaticFiles` reads the request URI. Its `route()` takes the decoded remainder from the router.
  Resolve the configured root and the requested file on every request so switching a symlink to a new release takes effect.
  GET takes the length and streams the bytes from the same open file so an atomic replacement cannot mix versions.
  Read every range from that descriptor at its own offset because concurrent readers can share a cached file.
  Pin the descriptor while caching its identity to prevent inode reuse. Bypass the cache in the ctime second:
  two writes can have identical stat fields. Large-file validators must not read the payload.
  Only immutable deployments with an explicit asset build ID can reuse large-file tags across cache lifetimes.
  EncodeResponse uses the same file representation for a byte-range GET and its 304, so both use the same validators.
  Preserve Accept-Ranges on a static 412 so EncodeResponse can return 406 when the request forbids the file encoding.
  The codec derives Content-Length for a 206 from the body size. Setting that header on the response makes
  framing fail. Multipart streams have no trailers so HTTP/1.0 can use close-delimited framing.
  Arena checks the extension-based types `text/css`, `application/javascript` and `application/json`.

- The server sets the body size limit and minimum transport rate. Methods that collect a body can set a smaller limit.
  A connection can reuse its body input while the minimum rate is disabled. With a configured rate, every
  exchange starts with a fresh allowance. Its transport reader never retains the request.
  For a stream at the limit, read once more to distinguish EOF and trailers from an extra byte.
- Codecs declare the canonical name first and any aliases after it. Match all names case-insensitively and advertise only canonical names.
- Skip identity and empty list elements when counting request coding layers.
- Resolve supported built-in decoders once in the server constructor. An explicit list replaces the defaults.
- Validate every request coding before taking the body. Apply decoders in reverse order and limit each layer. Negotiate one response encoder, breaking ties in registration order.
- EncodeResponse negotiation adds Accept-Encoding to Vary on both compressed and identity variants.
  The encoder reads the source on demand, weakens strong ETags and drops digests of the original bytes in headers
  and trailers. HEAD and 304 describe the negotiated encoding without sending a body.
- One buffer belongs to the connection. Finish writing the response before checking whether the incoming body
  ended. `Request::echo()` hands the reader to a 200 response, including its trailers. It uses the same single
  claim as `RequestBody::getIterator()`. The response writer can read it after the handler returns. The caller sets response
  headers explicitly. The Arena `POST /echo` streams the upload. Its compliance route `POST /spec` reads the
  whole body under the server limit before returning the bytes, so framing errors surface before the final status.
- For HEAD, the server writer frames an ordinary handler response with an empty wire body. The exchange
  still closes the original body. An empty handler body may stand in for an unknown representation length.
- Server\Log and Server\AccessLog subscribe independently to server events and request events respectively.
- RequestEnded exposes the response selected for writing even if the write fails.
  Cancellation before selection leaves it null. Close the decoded request body before dispatching the event,
  even after an echo. Dispatch the event even if closing either body throws after the write.
  In that case `RequestEnded::$isResponseWritten` stays true.
- The writer takes the response body once, uses it for framing and writing, and closes it even on failure.
  Keep the incoming decoder to check for a direct echo and to decide whether the connection can be reused.
- Reuse requires zero remaining bytes for fixed-length input or ready trailers for chunked input.
- A final response head commits the response. If writing the body or its trailers fails, close the connection.
  A second status line would become part of the first response. A streaming echo can therefore start with 200
  and end with an incomplete response. A handler whose success depends on a complete upload reads the body
  through EOF before returning its response.
- A timeout on the whole request head includes every fragment. The body idle timeout starts anew on each
  transport read, including reads of chunk framing. A keep-alive wait expires silently before the next request.
- Each accepted socket occupies one slot until it closes. Shutdown must wake the supervisor even when
  the accept loop is waiting for a slot. That is why it waits on `Net\Server::awaitClose()`.

- The Router constructor calls a private register() once per route.
  Registration parses the pattern once and indexes the route by each method. All requests share them.
  Use a remainder route for catch-all dispatch so it appears in match() and the route list.
  `Router::$list` contains each registered Route once in input order.
- Import the PHPStan types `Handler` and `ClosureHandler` from `Server` for server handlers. Write route handler signatures inline.
  Both constructors accept a callable and store its closure.
- $context->get(ROUTE_MATCH) reads the match bound by the router for its handler.
  RouteMatch holds the registered Route. Each match keeps its own parameters when nested routers handle the same request.
- Special targets have no route match. Dispatch answers
  `OPTIONS *` with 204 and rejects authority-form `CONNECT` with 501 because the server does not implement tunnels.
- A method can be a numeric token. PHP casts decimal string array keys to integers, so convert method keys back to strings in MethodNotAllowed.
- On a method mismatch, dispatch adds OPTIONS to Allow. For OPTIONS it consumes any unclaimed request body so the connection
  can be reused and returns an empty 200. An explicit OPTIONS or any-method route handles its own body and response.
- Resolve RequestStarted, RequestEnded, ConnectionAccepted and ConnectionClosed once per listener with Dispatcher::for().
  Dispatch error events directly when the error occurs.
  The router checks for listeners before creating RouteMatched.
  RequestStarted, RouteMatched and RequestEnded carry the same request object.
- Match the trusted proxy against the TCP peer once per connection. Read the client IP and scheme from each
  request because the proxy can reuse a connection across clients.
- Configure the error handler on the server. Middleware and the router share the configured ErrorHandler through Context::$errorHandler.
  HTML is the default. The JSON handler uses RFC 9457 with the implicit about:blank type and omits the title
  when the status has no known reason phrase. Both formats expose only the status and its reason phrase.
  The router owns Allow. Error handlers format responses before the final head. If formatting a 500 fails,
  preserve the original failure for ConnectionHandlingFailed and attempt an empty 500 only before writing starts.
  Attach formatting, write and body cleanup errors to that failure with `Thesis\Suppressed`. Propagate cancellation.
- Match a requirement against its parameter value. Wrapping fragments together in capturing groups
  changes numbered backreferences and can mistake user-named captures for route parameters.
  Compound segments can share one expression when each parameter is unconstrained or repeats one
  supported character class. Use lazy repetitions to keep the shortest complete split. Fall back
  to independent matches for other fragments and when the combined match hits a PCRE limit.
  On PHP 8.6 aarch64, lookup of a 2048-digit serial followed by two letters took 8.15 µs instead
  of 1.57 ms (eight alternating pairs). Mixed lookup at 2048 iterations used 102.79M instructions
  against 111.27M with independent requirements throughout, and 4,800 more bytes of peak memory.
- Register `[/]` with the route. Trimming request paths would change the value captured by a remainder.
- At the root, an omitted suffix can follow an empty literal segment: `//{id?}` also matches `/`.
- Match a complete path before checking the case-sensitive method. A more specific path owns its 405.
  On that path, try the exact method, GET for HEAD, then the null-method fallback with the original request method.
- Route an absolute URI with an empty path as `/`. Keep the empty path for `OPTIONS *` and authority-form `CONNECT`.
- Patterns contain decoded literals. Reject encoded slashes and NUL before decoding the raw request path once.
  Preserve empty segments, plus signs and dot segments. Router and standalone StaticFiles start with `getRawPath()`.
  Rejected: `getPath()` removes dot segments (`/a/../b` becomes `/b`) and leaves escapes such as `%20`
  encoded, while a file or route parameter can contain a space.

### Decisions

- Keep the connection task across idle reads for now. A readiness callback reduced idle heap use,
  but the prototype skipped idle deadlines and two of its three paced runs overran the client
  schedule. See [idle connection GC measurements](performance.md#cycle-collection-on-idle-http-connections).

- Use `SO_REUSEPORT` for workers that listen on the same TCP port. A separate process
  distributing connections doubled the time to reach a million connections on Arena.
  Check per-worker load as well as connection counts. See
  [the keep-alive measurements](performance.md#how-much-does-the-keep-alive-connection-split-matter).

- For Arena latency runs record worker CPU masks, time waiting to run and `gc_status()` alongside p99.
  zrk includes time spent behind each connection's send schedule. On two dedicated cores the workers
  could wait seconds in total for CPU without a single GC run. Set affinity in the process launcher.
  See [worker placement](performance.md#worker-placement-in-latency-1m).

- Exact paths have their own table. Dynamic paths share segment prefixes. Try literal children before
  expressions, ordinary parameters and the remainder. Only try another branch after an incomplete path.
  After registration, index a final plain parameter by prefix only when its parent has no literal or expression children.
  Record which nodes have only literal children so lookup can skip all fallback checks there. The exact
  table stores the route and match per method, including HEAD for GET when there is no explicit HEAD.
  Together these changes cut Tally instructions for mixed lookup from 120.44M to 105.19M at 2048
  iterations on PHP 8.6 aarch64. Peak memory in that benchmark grew from 785,552 to 817,480 bytes.
  Rejected: using a compressed tree or generated PHP for every path. On small and medium sets of
  simple routes the tables won mixed lookup. Generated PHP won the large two-parameter case.

- The constructor takes the configuration and handler. Bind all endpoints before accepting in `start()` so a DI container can build the server
  without opening sockets and the application sees a bind failure at startup.
- An integer endpoint in `Config` is a TCP port on `127.0.0.1`. Strings starting with `/` are absolute Unix paths.
  Other strings must be numeric TCP addresses with a port and brackets around IPv6. A relative path needs `UnixEndpoint`.
- Both endpoint types own their backlog. TCP owns `reusePort` and `noDelay`. TLS and connection limits use endpoint overrides over config defaults. Each listener counts connections separately.
  All listeners share one shutdown deadline. Close them all before joining the serving task.
- Like the AMQP client, the server starts a daemon in the group passed to `start()`. It returns once the daemon
  has started every listener. The owner calls `stop()` from outside request handlers because it waits for every active exchange.
- Use `queue()` for the first disconnect check. TLS may already have buffered bytes without a new kernel event.
  Checking before `Exchange::run()` could take a byte from the body before the exchange creates its decoder.
  The connection cancels the queued check on close. The socket owns the subsequent `onReadHangUp()` subscription,
  which watches for kernel shutdown on epoll or readability on other backends and TLS.
  While the decoder owns the stream, wait for it to finish before queuing another check.
  Keep any pipelined byte for the next head and resume checks at the next exchange.
  Cancel the connection task on EOF or a read failure.
  Rejected: a group and reader daemon per exchange. They roughly halved
  short GET throughput even for synchronous handlers (see performance.md). With the lazy scopes in
  `499def1`, an unused group raised the median in-memory plaintext GET from 3.67 to 5.01 µs.
  A handler can open a group for parallel work that finishes before it returns. A streaming body can
  produce bytes as the server reads it. Revisit per-exchange groups if middleware needs an owned task
  to keep running after the handler returns until the server finishes writing the response.

- The listener registers each connection before spawning its task so shutdown sees it even before TLS negotiation.
  Start the task with the bound Connection::serve method. The connection already holds the socket.
  Keep only a weak reference to the listener so an idle stack cannot reach the other connections.
  Startup failure closes bound listeners, including those whose tasks have yet to start. A successful start has
  entered every listener's run loop, where each listener closes its own listening socket on exit.
  It drains active exchanges on shutdown.
  Each connection closes its own transport. Report a connection subscriber failure within that connection.
  A failing subscriber to a close or failure event ends dispatch there. Report both errors through PHP's
  error log once because dispatching another event could call the same subscriber. Cancellation still propagates.
  The head reader and body decoders share the connection buffer so bytes after a body survive for the next request.
  Each accepted request runs in a fresh exchange. The connection is active until that exchange returns or throws.
  When shutdown starts, the listener calls `stop()` on each
  connection before returning control to handlers. An idle connection closes immediately. An active
  connection finishes the current exchange. Stopping sets its remaining request count to zero. The exchange
  reads the same request limit when deciding which persistence headers to send.
  Tests and benchmarks run the same connection loop with an in-memory reader and writer.
- Each connection keeps its last parsed head if the wire head fits in 1 KiB, excluding the final delimiter.
  Reuse the immutable head only on a byte-for-byte match, including the request line.
  The connection fixes the transport scheme and proxy trust. For a trusted peer, the cached head
  includes the forwarding fields.
  Create the request and its body reader anew even when two heads match.
  Rejected: [reusing fields across request lines](performance.md#changing-the-request-line-on-a-keep-alive-connection).
  A changing incoming request ID prevented reuse. Misses cost more CPU and each cached head retained more memory.
- The listener tracks socket operations with the same positive timeout in start order. A keep-alive read and
  a response write can share a timer when their timeouts match. Different durations need separate queues.
  Key each entry by operation: a second write can wait for the same socket while the first still owns it.
  Keep the operation kind in the queue. An expired idle read closes normally so the last response can
  finish reaching the client. An expired write aborts the socket and throws `WriteFailed`.
  Timestamp a write before its immediate attempt. Queue only a write with bytes left, and close the socket
  if cancellation interrupts the rest after a partial write.
  With a zero socket timeout, try the operation immediately. Expire it if it needs to wait. Use `writeSome()`
  for this probe because cancelling a partial `write()` closes the socket before the server can abort it.
- A completed write means the transport took the bytes. A slow reader can leave the whole remaining
  response in the kernel send queue, even after idle close. When measuring memory, check the server's
  cgroup socket charge alongside PHP heap. Once all writes complete, no write deadline remains.
  See [slow readers and TCP send queues](performance.md#slow-readers-and-tcp-send-queues).
- Rejected: exposing `TCP_NOTSENT_LOWAT` on `TcpEndpoint` and `Net\Server::listen()` for the Arena workload.
  The Linux network namespace setting gave the same reduction in queued bytes. Revisit the API if
  listeners sharing a namespace need different thresholds.
- For a positive body idle timeout, probe the socket before starting a timed read. Check cancellation before
  consuming bytes. Limit immediate probes to two per connection per tick to keep short requests responsive.
- Give other tasks a turn before reading each request head. For a keep-alive socket with an empty buffer and a shared
  deadline queue, let the idle reader yield. When another socket operation is pending, start the idle
  deadline before yielding. This gives the peer time to send its next request while other clients run.
  A lone read starts its deadline after yielding. Use `Socket::read()` in both cases. It tries the socket
  before waiting for readability. A separate `tryRead()` repeats the empty read and EOF check on a miss.
  If the first bytes match the last head including its final delimiter,
  keep only the trailing bytes in the buffer. They may include a body and a pipelined request.
  Read up to 16 KiB at the start of each keep-alive request, bounded by the configured head limit.
- The keep-alive read can receive a whole head under the idle timeout. Keep bytes after its delimiter
  for the body or next request. Only a head that still needs bytes needs a head timer.
- Keep-alive has no request count limit by default. This lets busy clients reuse the socket without periodic
  reconnects. The idle timeout still applies between requests. An explicit request limit closes after the last response.
- Write a small string body with its response head. Reading a stream can wait for the peer to receive
  the head, so send the head before reading a streaming body. A fixed-length echo of up to 16 KiB can share
  that write when the connection already has all its remaining input. A large string is already in memory:
  send it in blocks of up to 64 KiB to amortize the socket write and its timer. Read a regular File in blocks of up to 16 KiB. Other streaming reads stay at 8 KiB.
- Read Unix seconds for Date on final responses, including errors. The final WallClock follows system time.
  For any other PSR-20 clock, read its timestamp on each response. Format the time in UTC and preserve
  a Date supplied by the handler.
  Each connection reuses its last encoded length-framed response head up to 1 KiB for a string body when its length,
  status, version, persistence, ordered fields and wall-clock second match. HEAD and CONNECT have their own framing rules.
  A string body with trailer fields uses the head formatter. The formatter reads a custom body's trailer state once.
- A fixed-length body already in the buffer has passed the size check and cannot wait on the transport.
  Its fixed-length reader still tracks unread bytes. Wrap it when the first read must send `100 Continue`.
- A partially buffered fixed-length body still needs failure tracking and may need to send 100 Continue.
  Its declared length has passed the size limit, so the server passes a running decoded-byte budget to
  `BodyReader` only for chunked input.
- Only try to collect a buffered chunk after `readBytes()` claims the request body. Use the smaller of the
  server and collection limits. Leave pending Continue responses, completion callbacks and oversized bodies
  to the streaming reader so it preserves the order of writes, notifications and errors.
- Keep full duplex implicit. Echo already transfers the reader, and a response wrapper can keep reading it.
  Defer a public opt-in on the request, body or context until another use case needs one.
- After writing a persistent response, skip an unclaimed fixed-length body already in the connection buffer.
  The HTTP Arena example explicitly drains `/spec/headers` because Arena requires it to read and discard every body.
  Check the claim again after the write because a streaming response may take the body. Preserve pipelined bytes.
  Close after other unread bodies. Draining them would compete with any outstanding application read and would need
  a separate size limit and deadline. With `Expect: 100-continue`, reading just to discard would invite an upload
  the handler already rejected. A handler can return 403 immediately and let the server close the connection.

## HTTP/1 codec

The server heads live in `Server\Internal\Http1`. Client and server share HTTP/1 fields, framing and body readers in `Internal\Http1`. Content-Length and chunk sizes require 64-bit PHP.

### Invariants that must not be broken

- Strict, not liberal. Any input that two recipients could understand differently throws `MalformedMessage`:
  nothing is guessed or repaired, and nothing is read after it. Rejected: a bare CR or LF, obs-fold, a space
  before a colon, a name that is not a token, a control character in a value, `Content-Length` together with
  `Transfer-Encoding`, a `Content-Length` that is repeated, is a list or is not 1 to 18 digits, a transfer coding
  other than a single `chunked` after ignoring empty list elements (`gzip, chunked` too), any `Transfer-Encoding` in HTTP/1.0,
  a missing or repeated `Host` in HTTP/1.1, a `Host` that is not a host with an optional port, a chunk size that is not
  1 to 15 hexadecimal digits, anything but CRLF after the data of a chunk, a framing field in trailers.
- Reject Content-Length together with Transfer-Encoding before checking the coding list. Return 400 when
  chunked is repeated or absent from the end of the list, and 501 for an unsupported coding before chunked.
  If the method alone exhausts the head limit, return 501. A large header section still gets 431.
- A parser changes one thing: in a target that is a path it percent-encodes `[ ] \ ^ `` ` `` { | }`.
  Browsers send these bytes unescaped (`?filter[name]=x`), and `Uri\Rfc3986\Uri` cannot hold them.
- No backtracking regular expressions. No `(int)`, `intval()`, `hexdec()` or `is_numeric()` on bytes from a peer
  before the bytes are checked: first `strspn()` or `strcspn()` over a fixed set, then the cast.
- Both head constructors check each Upgrade protocol as a token with an optional slash and version token.
  Upgrade bypasses `Headers` when written, so its arguments need the same check as incoming values.
- The fields that `Connection` names are removed together with `Fields::OF_CONNECTION`: they are meant
  for this hop only. This happens while parsing, before any code adds a header, so a client cannot make a proxy
  drop a header that the proxy has added (the hop-by-hop attack).
- Trailers stay separate from headers. `ChunkedReader::$isComplete` becomes true after the reader consumes
  the zero chunk and the entire trailer section. `trailers()` returns the saved fields at completion
  and throws while they are pending.
- The HTTP/1.1 formatter uses chunked framing when trailers are present, announced by `Trailer`, or still pending.
  HTTP/1.0 responses and responses without a body reject trailers.
- `FixedLengthReader` consumes exactly the declared body bytes, preserves the next message in the connection
  buffer and reports premature connection EOF as `ReadFailed`. Closing either HTTP/1 decoder leaves the
  transport to its connection owner.
- `FixedLengthReader` and `ChunkedReader` throw `ConcurrentRead` on overlapping reads so the pending read
  retains exclusive access to the body boundary. The shared buffer can gain bytes while the source waits,
  so another read could otherwise consume them without calling the source.
- The request method and response status decide whether a response has a body. For eligible HEAD and 304,
  `Content-Length` stays in `Headers` as representation metadata and `ResponseHead::$length` remains zero.
  Representation length has the same 18-digit bound on input and output. Status 1xx and 204 forbid
  sending it even for HEAD.
- Chunk size and trailer lines require CRLF. Reject a bare LF immediately, even if the peer keeps the socket open.
- A chunked body that is cut short fails with `ReadFailed`. Return `null` only after the last chunk and all trailers.
- After a malformed chunk or trailer, every later read reports the failure. The decoder may have
  consumed the offending line, so retrying the parser could interpret the next line as a fresh chunk.
  Check the trailer count as each line arrives, even when the final empty line has not arrived.
- `ChunkedReader` changes its state only when a step is complete, so a cancelled read continues from the same
  step: the CRLF after a chunk, the size line, each line of the trailers.
- An error message quotes bytes from a peer through `Internal\quote()`: escaped (log injection) and cut
  to 64 bytes.
- The number of fields is limited before the fields get into an array: PHP arrays do not randomize their hash,
  so thousands of colliding names would make the parsing quadratic.
- The head formatter rejects `Fields::OF_CONNECTION` in message headers, with the representation-length
  exception above. The parser extracts framing before dispatch. The server exposes an explicit Content-Length
  as the size of the incoming encoded payload, even when the application reads decoded bytes.

### Decisions

- Rejected: a lazy `Headers` proxy. If its initializer suspends, another reader of the proxy can see an
  uninitialized object. The codec publishes a complete immutable `Headers` at the end of the trailer section.
- `Framing` is an enum, not `?int $length` with flags. A response to `HEAD` (no body, maybe a `content-length`
  header) differs from a body of zero bytes (`Content-Length: 0`), and the body of a response without framing
  fields lasts until the connection is closed.
- A response is written in the version of its request (as Go does), so a head decides by its own version:
  HTTP/1.0 writes `Connection: keep-alive` to stay open and has no chunks, HTTP/1.1 writes `Connection: close`
  to close.
- An empty line before a request line is rejected, though RFC 9112 lets a server skip one. A server that wants
  to skip the line must do it before it calls `parse()`.
- An absolute target (`GET http://host/path`) wins over `Host`, as RFC 9112 says, and must be a valid URI
  as it was sent: the bytes that browsers leave unescaped are percent-encoded only in a path.
  Only a client of a forward proxy sends an absolute target.
- Chunk extensions are parsed and ignored, as RFC 9112 requires, and a chunk size line is limited to 256 bytes.
  Without a limit a peer could send kilobytes of extensions with every byte of the body
  (CVE-2023-39326 in Go).
- `MalformedMessage` extends `Thesis\Io\IoException`: a chunked body throws it from `Reader::read()`, whose
  contract is "an `IoException` on any failure". Its `$status` is the status of the response that a server sends
  to such a request (400, 431, 501, 505).
- Rejected: one push parser that takes bytes and emits events (h11). A head is parsed by a pure function
  from a string, which the caller has cut at the empty line (`Buffer::fillUntil()` does it with a limit
  and without rescanning). A chunked body is parsed by a `Reader` that wraps a `Reader`. Both run in tests
  on strings, with no socket and no fiber, and a timeout is just the cancellation of the caller.
- Rejected: one regular expression to split and validate each field line. It made a request with a 3 KB
  cookie slower and gave no consistent gain across header sizes on PHP 8.6.
- The codec checks wire syntax before interpreting framing. It passes message fields to the normal `Headers`
  constructor, which checks their names and values. Rejected: an unchecked header constructor, which would
  let callers put invalid fields on the wire.

### Tests

- A rejection is asserted with its status and its whole message (`rejection()` in `tests/Server/Internal/Http1/helpers.php`),
  so a test fails when an input is rejected for a reason other than the one the test names.
- Keep regression cases for ambiguous request heads in `RequestHeadParseTest`.
- For a cancelled request-body read, capture the remaining bytes in shielded cleanup and assert them after joining
  the task. An assertion inside the cancelled task can be lost when the task ends in cancellation.
