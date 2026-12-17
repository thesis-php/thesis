# HTTP/1 request and response heads on the server

The server heads live in `Server\Internal\Http1`. Apply the [shared codec rules](../../http/agents/http1.md)
to field validation, framing and body readers.

## Request targets

- The only change the parser makes to a path target is to percent-encode `` [ ] \ ^ ` { | } ``
  in the path or query.
  Browsers send these bytes unescaped (`?filter[name]=x`), and `Uri\Rfc3986\Uri` cannot hold them.
- An empty line before a request line is rejected, though RFC 9112 lets a server skip one. A server that wants
  to skip the line must do it before it calls `parse()`.
- An absolute target (`GET http://host/path`) wins over `Host`, as RFC 9112 says.
  Only a client of a forward proxy sends an absolute target. It must be a valid URI as sent.
  The parser only applies the escaping above to targets starting with a slash.

## Request fields and limits

- Require exactly one `Host` in HTTP/1.1. Reject a repeated `Host` in either version.
  When present, `Host` must contain a host and an optional port.
- Match the trusted proxy against the TCP peer once per connection. Read the client IP and scheme from each
  request because the proxy can reuse a connection across clients.
- If the method alone exhausts the head limit, return 501. A large header section still gets 431.
- The parser extracts framing before dispatch. The server exposes an explicit `Content-Length`
  as the size of the incoming encoded payload, even when the application reads decoded bytes.

## Request head reuse

- Each connection keeps its last parsed head if the wire head fits in 1 KiB, excluding the final delimiter.
  Reuse the immutable head only on a byte-for-byte match, including the request line.
  The connection fixes the transport scheme and proxy trust. For a trusted peer, the cached head
  includes the forwarding fields.
  Create the request and its body reader anew even when two heads match.
  Rejected: reusing fields across request lines. See the
  [keep-alive measurements](../performance.md#changing-the-request-line-on-a-keep-alive-connection).
  A changing incoming request ID prevented reuse. Misses cost more CPU and each cached head retained more memory.
- Read up to 16 KiB at the start of each keep-alive request, bounded by the configured head limit.
  If the first bytes match the last head including its final delimiter, keep only the trailing bytes
  in the buffer. They may include a body and a pipelined request.

## Response heads

- Write a response in the version of its request, as Go does. Each head uses its own version.
  HTTP/1.0 writes `Connection: keep-alive` to stay open and has no chunks.
  HTTP/1.1 writes `Connection: close` to close.
- Reject trailers on HTTP/1.0 responses and responses without a body. Validate any explicit representation
  length against the method and status using the [HEAD and 304 rules](../../http/agents/http1.md#fields-and-framing).
- Read Unix seconds for Date on final responses, including errors. The final `WallClock` follows system time.
  For any other PSR-20 clock, read its timestamp on each response. Format the time in UTC and preserve
  a Date supplied by the handler.
- Each connection reuses its last encoded length-framed response head up to 1 KiB for a string body when its length,
  status, version, persistence, ordered fields and wall-clock second match.
  HEAD and CONNECT have their own framing rules.
  A string body with trailer fields uses the head formatter. The formatter reads a custom body's trailer state once.

## Tests

- Assert a rejection with its status and whole message using `rejection()` in
  `tests/Server/Internal/Http1/helpers.php`. This catches rejections for the wrong reason.
- Keep regression cases for ambiguous request heads in `RequestHeadParseTest`.
- For a cancelled request-body read, capture the remaining bytes in shielded cleanup and assert them after joining
  the task. An assertion inside the cancelled task can be lost when the task ends in cancellation.
