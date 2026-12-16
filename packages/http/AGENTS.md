# thesis/http

## Invariants that must not be broken

The client and server depend on the shared headers, cookies, body readers and HTTP/1 framing in this package.

- Test shared types and wire formats here. Client and server tests cover how their messages and connections
  use them, including how a framing or content-coding error reaches the caller or the peer.
- Keep malformed chunk cases in `ChunkedTest`. Its `ScriptedReader` tests the decoder with every piece size
  and with a failure before every read.
- Server request bodies and client response bodies extend `Body\Internal\IncomingBody`.
  Each message gives its decoded reader to one consumer, even for an empty body. Claim it before any wait.
  Only the reader can continue from a partial read. Save trailers before closing after EOF.
  After a transfer the caller owns the reader and trailers.
- Claim chunks before returning the iterator. A generator discarded before its first iteration never runs
  its finally block. A PendingBody owns the reader until the generator starts.
- A file body can return fewer bytes than requested. Infection's file wrapper can make a large regular-file
  read return 8192 bytes. A test that expects the whole block in one read falsely kills unrelated mutants.

- Trailer fields may be pending until the reader finishes.
- Only client requests retain a replay source. Once a server response hands off its body, keeping response metadata
  must not keep the payload alive.
- Chunks advances its producer only after the reader asks for more bytes. An SSE producer may wait
  indefinitely for the next event, so advancing early would also delay the current event.
- Chunks declares possible trailers for generators and factories before the first read. The constructor gets
  the generator from the factory and leaves iteration to the reader.
- `Headers` cannot hold a name that is not a token, or a value with a control character other than the tab.
  The class itself prevents response splitting, there is no "escape it later". Its state is private
  and changes only through its own methods.
- In `Fields::lines()` and `Headers`, validate the whole value before calling `trim()`. Only spaces and tabs
  can then be trimmed. Trimming first would hide a trailing CR or a leading NUL. When quoting a rejected
  wire value, strip only spaces and tabs so the offending byte stays visible.
- PHP turns a numeric name of `Headers` (`1`) into an int key of the array. The keys are cast back to strings
  when iterating. The codec reads the underlying array and casts names when it writes them.

## Decisions

- Keep `IncomingBody` internal. Its subclasses inherit the single claim and the read methods directly.
  Wrapping it would add an object per body and repeat the forwarding methods. Each package exposes
  a sealed interface with `takeReader()` for direct access to the decoded stream. The server adds
  form parsing. The client lets the caller release an unread download without waiting.
  A shared public interface can wait until a caller needs to accept both kinds of body.
- HTTP token validation and chunk extension parsing share `Internal\TOKEN_CHARS`. Rejected: a static
  `Token` class. It only wrapped the alphabet and the `isToken()` check.

- A method is a string and a status is an int, so callers can use custom values such as `PURGE` and 299.
  `Method` and `Status` give these values names such as `Method::GET` and `Status::OK`.
  HTTP/1 writes the phrase from `Status::reasonPhrase()`, or an empty phrase when the lookup returns null.
  Rejected: a list of all the methods (`METHODS`). It invites a check with `in_array()`, which refuses valid methods.
- `Headers::get()` joins the lines with a comma, as RFC 9110 defines. Rejected: returning the first line
  (`Header.Get` in Go), which silently ignores a second `X-Forwarded-For` or `Authorization` line.
- `Headers` stores string values. Typed field descriptors can wait until callers need shared parsing and formatting.
- Keep `Headers::from()` public because both the client and server use it. Reuse an existing `Headers`
  object so message copies preserve the same immutable collection.
- In the `Headers` constructor, check and trim each value as it goes into the final list.
  Building a temporary list with `self::values()` meant copying every value a second time.
  Appending directly saved 17% of construction CPU for six fields and kept repeated lines in order.
- A repeated single string field can reuse its checked lines. Remember one exact input name and value
  up to 1 KiB together. Save the two strings by value because a caller's input array can contain references.
- `Headers` stores names in lowercase (HTTP/2 requires it). The HTTP/1.1 codec writes them as `Content-Type`
  (`ucwords()` by hyphens): lowercase names are valid, but some peers compare names case-sensitively.
  So `ETag` is written as `Etag`, as Go does.
- `InMemory::$size` reads the string length through a hook. In a PHP 8.6 microbenchmark, storing the length
  made construction with one size read 3% faster and with two reads 12% faster. Construction alone cost 13% more.
  Storing both size and trailer presence did not give a repeatable gain on the tracing-JIT Arena mix.
  In five alternating pairs before the time limit, the candidate lost three; the median paired change was −9.5%.
- Read Cookie fields separately and preserve repeated names in arrival order. Each SetCookie adds its own response header line.
- Rejected: using `Once` for incoming trailers. Reading before EOF must leave later reads able to see the final fields.
  `Once` can cache a premature exception or an unavailable value. The body owns its final fields and exposes them without advancing the reader.
- Encoded and decoded readers own a single source and zlib context. Keep them non-cloneable.
- HTTP deflate uses a single zlib-wrapped stream. Reject trailing data. Only gzip accepts consecutive members.
- Gzip limits the sum of decoded bytes across gzip members and reads. Validate through the end of the HTTP body so truncation and trailing garbage surface. Decoding is lazy, including checksum validation.
