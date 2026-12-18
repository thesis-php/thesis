# thesis/http

The client and server share this package's headers, cookies, body readers and HTTP/1 framing.
Content-Length and chunk sizes require 64-bit PHP. Read [shared HTTP/1](agents/http1.md)
before changing or reviewing field syntax, head codecs, framing, trailers, `FixedLengthReader`,
`ChunkedReader` or tests of these rules.

## Body ownership and streaming

- Keep `Bytes`, `File` and `Chunks` under `Thesis\Http\BodyReader` so one import covers the interface
  and its implementations. Incoming messages expose a body that transfers the reader through `takeReader()`.
- Server request bodies and client response bodies extend `BodyReader\Internal\IncomingBody`.
  Each message gives its decoded reader to one consumer, even for an empty body. Claim it before any wait.
  Only the reader can continue from a partial read. Save trailers before closing after EOF.
  After a transfer the caller owns the reader and trailers.
- Claim chunks before returning the iterator. A `PendingBody` owns the reader until the generator starts
  because a discarded, unstarted generator never runs `finally`.
- Trailer fields may be pending until the reader finishes.
- Only client requests retain a replay source. After handoff, server response metadata must not retain the payload.
- `Chunks` advances its producer only on demand. An SSE producer may wait indefinitely for the next event,
  so advancing early would delay the current event.
- `Chunks` declares possible trailers for generators and factories before the first read.
  Its constructor calls the factory. The reader starts iteration.
- When `Chunks::close()` drops the last reference to a suspended generator, its `finally` block can
  throw through `close()`. The reader stays closed. Describe this in prose. PHPStan sees only the
  property assignment and reports `throws.unusedType` for `@throws \Throwable` here.
- Keep `IncomingBody` internal. Subclasses inherit the claim and read methods. Wrappers would add an object
  per body and duplicate forwarding methods. Each sealed interface exposes `takeReader()` for direct access
  to the decoded stream. The server adds form parsing. The client can release an unread download without
  waiting. Defer a shared public interface until a caller needs both kinds of body.
- `BodyReader\Bytes::$size` reads the string length through a hook. In a PHP 8.6 microbenchmark, storing the length
  made construction with one size read 3% faster and with two reads 12% faster. Construction alone cost 13% more.
  Storing both size and trailer presence did not give a repeatable gain on the tracing-JIT Arena mix.
  In five alternating pairs before the time limit, the candidate lost three. The median paired change was −9.5%.
- Rejected: `Once` for incoming trailers. Before EOF it can cache a premature exception or an unavailable
  value and hide the final fields. The body owns those fields and exposes them without advancing the reader.

## Content coding

- Encoded and decoded readers own a single source and zlib context. Keep them non-cloneable.
- HTTP deflate uses a single zlib-wrapped stream. Reject trailing data. Only gzip accepts consecutive members.
- Gzip limits the sum of decoded bytes across gzip members and reads. Validate through the end of the HTTP body
  so truncation and trailing garbage surface. Decoding is lazy, including checksum validation.

## Methods, status codes, headers and cookies

- String methods and integer statuses allow custom values such as `PURGE` and 299.
  `Method::GET` and `Status::OK` name common values.
  HTTP/1 writes the phrase from `Status::reasonPhrase()`, or an empty phrase when the lookup returns null.
  Rejected: a list of all the methods (`METHODS`). It invites a check with `in_array()`, which refuses valid methods.
- `Headers` prevents response splitting by enforcing token names and rejecting control characters other than
  tabs in values before trimming. Keep its state private and change it only through its own methods.
- `Headers::get()` joins the lines with a comma, as RFC 9110 defines. Rejected: returning the first line
  (`Header.Get` in Go), which silently ignores a second `X-Forwarded-For` or `Authorization` line.
- `Headers` stores string values. Typed field descriptors can wait until callers need shared parsing and formatting.
- Both client and server need public `Headers::from()`. Reuse an existing `Headers` so message copies
  share the immutable collection.
- In the `Headers` constructor, check and trim each value as it goes into the final list.
  Building a temporary list with `self::values()` meant copying every value a second time.
  Appending directly saved 17% of construction CPU for six fields and kept repeated lines in order.
- A repeated single string field can reuse its checked lines. Remember one exact input name and value
  up to 1 KiB together. Save the two strings by value because a caller's input array can contain references.
- Read Cookie fields separately and preserve repeated names in arrival order.
  Each `SetCookie` adds its own response header line.

## Tests

- Test shared types and wire formats here. Client and server tests cover how their messages and connections
  use them, including how a framing or content-coding error reaches the caller or the peer.
- A file body can return fewer bytes than requested. Infection's file wrapper can make a large regular-file
  read return 8192 bytes. A test that expects the whole block in one read falsely kills unrelated mutants.
