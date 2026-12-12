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
  Drop application headers across origins. Claim an attempt before calling its factory, even when the factory throws or suspends.
  Replaying a string or factory creates an independent handoff that opens a reader on demand.
  A supplied reader is single-use. Return a redirect that would resend it with its response body readable.
- Install the cookie jar inside redirects. Store cookies when the response headers arrive and select them
  again for each destination. A domain cookie can only cover hosts in the same registrable domain.
  When the response arrives, discard expired cookies before evicting live ones to make room.
  Pool ownership and cookie sessions are independent.
- Refresh `resources/public_suffix_list.dat` from https://publicsuffix.org/list/public_suffix_list.dat.
  Keep the license, version, ICANN and PRIVATE rules, wildcard and exception markers. Encode Unicode labels as A-labels.

## Tests

- Keep the client alive when asserting that a failed response read closes its socket. Destroying the pool also closes
  sockets returned to it by mistake.
- The first test to load the public suffix list checks that the jar rejects a cookie for a public suffix and accepts
  a cookie for its registrable domain. Infection attributes the memoized load only to that test.
