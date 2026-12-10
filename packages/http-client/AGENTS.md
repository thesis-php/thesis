# thesis/http-client

The public entry is `Thesis\Http\Client`. Client code uses shared types and HTTP/1 framing from `thesis/http`.
Keep server classes out of this package.

- Client middleware delegates with an explicit request. Metadata copies share the streamed upload handoff.
  A short circuit closes an unclaimed upload. A pool slot stays with the response body through completion or close.
  A final response during an incomplete upload prevents socket reuse. Stop the writer without closing
  the read side, even if the socket accepted only part of the current chunk.
- Derived clients share the transport and pool. Middleware order belongs to each client.
- Decode only a representation the client negotiated. Preserve user-selected encodings, HEAD metadata and ranges.
- Follow redirects within the caller's deadline. Release each intermediate body before acquiring the next slot.
  Drop application headers across origins. Return the redirect when it would require replaying a stream.
