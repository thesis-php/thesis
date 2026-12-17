# Shared HTTP/1 codec

The client and server share `Thesis\Http\Internal\Http1` for wire fields, framing and body readers.
Each package owns its heads. For server targets, limits and response headers read
[server HTTP/1](../../http-server/agents/http1.md).

## Parsing and validation

- Throw `MalformedMessage` for any input that two recipients could understand differently. Never guess,
  repair the bytes or read further. Rejected: a bare CR or LF, obs-fold, a space before a colon,
  a name that is not a token or a control character other than a tab in a field value.
- Do not use backtracking regular expressions. Before using `(int)`, `intval()`, `hexdec()` or `is_numeric()`
  on peer input, check the bytes with `strspn()` or `strcspn()` over a fixed set.
- Quote peer bytes in errors with `Internal\quote()`. It escapes them to prevent log injection and cuts them
  to 64 bytes.
- Limit the field count before building the array. PHP arrays do not randomize their hash, so thousands of
  colliding names would make parsing quadratic.
- `MalformedMessage` extends `Thesis\Io\IoException` because a chunked body throws it from `Reader::read()`,
  whose contract requires an `IoException` on any failure. Its `$status` tells the server which response to send
  for a malformed request (400, 431, 501, 505).
- Rejected: one push parser that takes bytes and emits events (h11). A head is parsed by a pure function
  from a string, which the caller has cut at the empty line (`Buffer::fillUntil()` does it with a limit
  and without rescanning). A chunked body is parsed by a `Reader` that wraps a `Reader`. Both run in tests
  on strings, with no socket and no fiber, and a timeout is just the cancellation of the caller.
- Rejected: one regular expression to split and validate each field line. It made a request with a 3 KB
  cookie slower and gave no consistent gain across header sizes on PHP 8.6.
- The codec checks wire syntax before interpreting framing. It passes message fields to the normal `Headers`
  constructor, which checks their names and values. Rejected: an unchecked header constructor, which would
  let callers put invalid fields on the wire.

## Fields and framing

- In `Fields::lines()` and `Headers`, validate the whole value before calling `trim()`. Only spaces and tabs
  can then be trimmed. Trimming first would hide a trailing CR or a leading NUL. When quoting a rejected
  wire value, strip only spaces and tabs so the offending byte stays visible.
- PHP casts a numeric field name such as `1` to an integer array key. Both the `Headers` iterator and
  the codec that writes its underlying array must cast the name back to a string.
- `Headers` stores names in lowercase as HTTP/2 requires. HTTP/1.1 permits lowercase but some peers
  compare names case-sensitively. Use `ucwords()` with hyphens to write `Content-Type` and `Etag`
  (for `ETag`, as in Go).
- Both incoming and outgoing heads check each `Upgrade` protocol as a token with an optional slash and
  version token. Writing `Upgrade` bypasses `Headers`, so its arguments need the same check as incoming values.
- Remove fields named by `Connection` together with `Fields::OF_CONNECTION` during parsing. They belong
  to this hop only. Removing them before any code adds a header prevents the hop-by-hop attack where
  a client makes a proxy drop a header that the proxy has added.
- Reject `Content-Length` together with `Transfer-Encoding` before checking the coding list.
  Require a single `Content-Length` of 1 to 18 decimal digits. Reject repeated values and lists.
  Content-Length and chunk sizes require 64-bit PHP.
- Reject any `Transfer-Encoding` in HTTP/1.0. In HTTP/1.1 ignore empty list elements and accept only a
  single `chunked`. Set status 400 for repeated or missing final `chunked`, 501 for an unsupported coding
  before it (including `gzip, chunked`).
- The HTTP/1.1 formatter uses chunked framing when trailers are present, announced by `Trailer`, or still pending.
- The request method and response status decide whether a response has a body. For eligible HEAD and 304,
  `Content-Length` stays in `Headers` as representation metadata and `ResponseHead::$length` remains zero.
  Representation length has the same 18-digit bound on input and output. Status 1xx and 204 forbid
  sending it even for HEAD.
- The head formatter rejects `Fields::OF_CONNECTION` in message headers except for this representation length.
- Use the `Framing` enum in place of `?int $length` with flags. It distinguishes a response to `HEAD`
  (no body, possibly a `Content-Length` header) from a body of zero bytes (`Content-Length: 0`).
  When a response has a body but no framing fields, the body lasts until the connection closes.

## Body readers

- `FixedLengthReader` consumes exactly the declared body bytes, preserves the next message in the connection
  buffer and reports premature connection EOF as `ReadFailed`. Closing either HTTP/1 decoder leaves the
  transport to its connection owner.
- `FixedLengthReader` and `ChunkedReader` throw `ConcurrentRead` on overlapping reads so the pending read
  retains exclusive access to the body boundary. The shared buffer can gain bytes while the source waits,
  so another read could otherwise consume them without calling the source.

## Chunk extensions, cancellation and trailers

- Require 1 to 15 hexadecimal digits for each chunk size and CRLF after the data of each chunk.
- HTTP token validation and chunk extension parsing share `Internal\TOKEN_CHARS`. Rejected: a static
  `Token` class. It only wrapped the alphabet and the `isToken()` check.
- Parse and ignore chunk extensions as RFC 9112 requires. Limit the size line to 256 bytes by default.
  Without a limit a peer could send kilobytes of extensions with every byte of the body
  (CVE-2023-39326 in Go).
- Reject framing fields and `Host` in trailers.
- Trailers stay separate from headers. `ChunkedReader::$isComplete` becomes true after the reader consumes
  the zero chunk and the entire trailer section. `trailers()` returns the saved fields at completion
  and throws while they are pending.
- Chunk size and trailer lines require CRLF. Reject a bare LF immediately, even if the peer keeps the socket open.
- A chunked body that is cut short fails with `ReadFailed`. Return `null` only after the last chunk and all trailers.
- After a malformed chunk or trailer, every later read reports the failure. The decoder may have
  consumed the offending line, so retrying the parser could interpret the next line as a fresh chunk.
  Check the trailer count as each line arrives, even when the final empty line has not arrived.
- `ChunkedReader` changes state only after a complete step. A cancelled read resumes at the same step,
  whether reading the CRLF after a chunk, the size line or each line of the trailers.
- Rejected: a lazy `Headers` proxy. If its initializer suspends, another reader of the proxy can see an
  uninitialized object. The codec publishes a complete immutable `Headers` at the end of the trailer section.

## Tests

- Keep malformed chunk cases in `ChunkedTest`. Its `ScriptedReader` tests the decoder with every piece size
  and with a failure before every read.
