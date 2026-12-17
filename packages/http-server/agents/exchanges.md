# HTTP exchanges

## Request limits and buffering

- The server sets the body size limit and minimum transport rate. Methods that collect a body can set a smaller limit.
  A connection can reuse its body input while the minimum rate is disabled. With a configured rate, every
  exchange starts with a fresh allowance. Its transport reader never retains the request.
  For a stream at the limit, read once more to distinguish EOF and trailers from an extra byte.
- For a positive body idle timeout, probe the socket before starting a timed read. Check cancellation before
  consuming bytes. Limit immediate probes to two per connection per tick to keep short requests responsive.
- A fixed-length body already in the buffer has passed the size check and cannot wait on the transport.
  Its fixed-length reader still tracks unread bytes. Wrap it when the first read must send `100 Continue`.
- A partially buffered fixed-length body still needs failure tracking and may need to send 100 Continue.
  Its declared length has passed the size limit, so the server passes a running decoded-byte budget to
  `BodyReader` only for chunked input.
- Only try to collect a buffered chunk after `readBytes()` claims the request body. Use the smaller of the
  server and collection limits. Leave pending Continue responses, completion callbacks and oversized bodies
  to the streaming reader so it preserves the order of writes, notifications and errors.

## Content coding

- Codecs declare the canonical name first and any aliases after it. Match all names case-insensitively
  and advertise only canonical names.
- Skip `identity` and empty list elements when counting request coding layers.
- Resolve supported built-in decoders once in the server constructor. An explicit list replaces the defaults.
- Validate every request coding before taking the body. Apply decoders in reverse order and limit each layer.
  Negotiate one response encoder, breaking ties in registration order.
- `EncodeResponse` negotiation adds `Accept-Encoding` to `Vary` on both compressed and identity variants.
  The encoder reads the source on demand, weakens strong ETags and drops digests of the original bytes in headers
  and trailers. HEAD and 304 describe the negotiated encoding without sending a body.

## Echo and response writes

- One buffer belongs to the connection. Finish writing the response before checking whether the incoming body ended.
- `Request::echo()` hands the reader to a 200 response, including its trailers. It uses the same single
  claim as `RequestBody::getIterator()`. The response writer can read it after the handler returns.
  The caller sets response headers explicitly.
- The Arena `POST /echo` streams the upload. Its compliance route `POST /spec` reads the whole body under
  the server limit before returning the bytes, so framing errors surface before the final status.
- For HEAD, the server writer frames an ordinary handler response with an empty wire body. The exchange
  still closes the original body. An empty handler body may stand in for an unknown representation length.
- The writer takes the response body once, uses it for framing and writing, and closes it even on failure.
  Keep the incoming decoder to check for a direct echo and to decide whether the connection can be reused.
- A final response head commits the response. If writing the body or its trailers fails, close the connection.
  A second status line would become part of the first response. A streaming echo can therefore start with 200
  and end with an incomplete response. A handler whose success depends on a complete upload reads the body
  through EOF before returning its response.
- Write a small string body with its response head. Reading a stream can wait for the peer to receive
  the head, so send the head before reading a streaming body. A fixed-length echo of up to 16 KiB can share
  that write when the connection already has all its remaining input.
- A large string is already in memory. Send it in blocks of up to 64 KiB to amortize the socket write and its timer.
  Read a regular `File` in blocks of up to 16 KiB. Other streaming reads stay at 8 KiB.
- Keep full duplex implicit. Echo already transfers the reader, and a response wrapper can keep reading it.
  Defer a public opt-in on the request, body or context until another use case needs one.

## Connection reuse

- Reuse requires zero remaining bytes for fixed-length input or ready trailers for chunked input.
- After writing a persistent response, skip an unclaimed fixed-length body already in the connection buffer.
  The HTTP Arena example explicitly drains `/spec/headers` because Arena requires it to read and discard every body.
  Check the claim again after the write because a streaming response may take the body. Preserve pipelined bytes.
  Close after other unread bodies. Draining them would compete with any outstanding application read and would need
  a separate size limit and deadline. With `Expect: 100-continue`, reading just to discard would invite an upload
  the handler already rejected. A handler can return 403 immediately and let the server close the connection.
