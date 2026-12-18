# thesis/http-server

The server and its messages live here. The client and its messages live in `thesis/http-client`.
Cookie field types, headers, body readers and shared HTTP/1 codecs stay in `thesis/http`.
Shared header syntax lives in `Thesis\Http\Internal`. Content-Length and chunk sizes require 64-bit PHP.

- A message carries the meaning of HTTP. Protocol version, reason phrase and framing belong to the codec.
  The codec uses the server message types. Messages use no codec types.
- Each request has one identity and one body handoff. All metadata copies of a response share one handoff.
  The shared streaming interface `Thesis\Http\BodyReader` gives its namespace to the built-in readers
  `BodyReader\Bytes`, `BodyReader\File` and `BodyReader\Chunks`.
- Each connection owns its transport and buffer. Each accepted request runs in a fresh exchange.
  Finish writing the response before deciding whether to reuse the connection.

## Topics

Before changing or reviewing the server, read the topics that cover the work.

- Read [messages](agents/messages.md) for request IDs, URIs, query strings, body claims, forms, response copies
  and cleanup. For shared body, header and content coding contracts, also read [thesis/http](../http/AGENTS.md).
- Read [handlers](agents/handlers.md) for context keys, middleware, retries, CORS, events, logging and error handling.
- Read [routing](agents/routing.md) for route registration, path decoding, requirements, method dispatch and matches.
- Read [static files](agents/static-files.md) for file handles, cache entries, validators, ranges and their encoding.
- Read [connections](agents/connections.md) for endpoints, startup, shutdown, disconnects, scheduling,
  keep-alive reads, deadlines, slow readers and worker placement.
- Read [exchanges](agents/exchanges.md) for upload limits, buffering, `100 Continue`, content coding, echo,
  response writes, unread bodies and connection reuse.
- Read [server HTTP/1](agents/http1.md) for request targets, proxy trust, head limits, head reuse, response headers,
  server parser tests and tests of cancelled request-body reads.
- Read [shared HTTP/1](../http/agents/http1.md) for either head codec, wire fields, framing, trailers,
  `FixedLengthReader`, `ChunkedReader` or tests of these rules.

## Performance

Before HTTP/1 performance work, read [How to compare runs](performance.md#how-to-compare-runs).
Then read only the sections below that cover the change, including their rejected approaches.
Stop at the next heading of the same or higher level.

- For Arena comparisons use the [H1 baseline](performance.md#http-arena-h1-baseline).
  For new experiments see [what to measure next](performance.md#what-to-measure-next).
- For parsing see [changing headers](performance.md#building-headers-when-requests-vary),
  [request line changes](performance.md#changing-the-request-line-on-a-keep-alive-connection)
  or [codec performance](performance.md#http1-codec-performance).
  For dispatch, query parsing and subscriptions see [routing and events](performance.md#routing-and-events).
- For scheduling see [socket I/O](performance.md#socket-reads-and-writes) and
  [rejected changes](performance.md#scheduling-changes-rejected-so-far).
  For [queues and timers](performance.md#async-queue-cancellation-and-timer-checks) or
  [disconnects](performance.md#peer-disconnect-cancellation), use the corresponding section.
- For uploads see [allocation](performance.md#request-body-allocation),
  [buffered chunks](performance.md#collecting-a-buffered-chunked-post)
  or [streaming](performance.md#streamed-request-bodies-on-async).
  For writes see [response framing and TLS](performance.md#response-framing-and-tls)
  or [gzip](performance.md#gzip-responses).
- For scaling see [workers and tail latency](performance.md#workers-and-tail-latency)
  or [memory and cycle collection](performance.md#memory-at-high-concurrency).
- For files see [validators and ranges](performance.md#static-file-validators-and-byte-ranges),
  [worker latency](performance.md#moving-the-range-read-to-a-worker),
  [worker chunk sizes](performance.md#one-group-owned-file-worker)
  or [native copies](performance.md#native-file-to-socket-copy-in-php-86).
  For stalled downloads see [TCP send queues](performance.md#slow-readers-and-tcp-send-queues).
