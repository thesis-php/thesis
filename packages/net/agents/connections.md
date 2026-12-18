# Connecting, listening and resolving names

## Connections and addresses

- A host name never reaches `stream_socket_client()`/`stream_socket_server()`: PHP resolves it with a blocking
  `getaddrinfo()`. `Socket::connect()` resolves through a `HostResolver`.
  `SocketListener::listen()` takes IP addresses only.
- Import only connected plaintext streams without buffered input. The socket owns the stream from then on.
  Keep the transport flag private to `Socket::create()` so callers can pass a TLS host only for TCP and
  a fallback peer path only for Unix.
- A second connection to a peer uses the selected IP and port and keeps the original TLS host name. For Unix,
  prefer an absolute address reported by the kernel. When the bound name is relative, use the original dial
  path, made absolute before the first wait since the working directory can change before the next connection.
  Use the same connector for `connectPeer()` and an initial connection. It closes the stream if the wait is cancelled.
- The resolver and `Socket::connect()` use `Internal\asciiHost()` (UTS #46, ext-intl) for internationalized names.
  DNS and certificates know only the ASCII form, so the TLS peer name must be that form too.
- A numeric IPv6 host uses its unbracketed form as the default TLS peer name. Brackets belong to the endpoint syntax.
- `InetAddress::fromString()` requires brackets around IPv6 so the address and port are distinct. The internal parser
  splits PHP stream names at the last colon so it can also read unbracketed IPv6 names returned by PHP.

## Happy Eyeballs

- `Socket::connect()` tries IPv6 first and has no timeout of its own. Happy Eyeballs limits the delay from a dead
  family to 250 ms instead of a timeout per address. The caller bounds the whole call with `timeout()`.
- Happy Eyeballs starts IPv6 as soon as AAAA yields an address. A positive A answer waits up to 50 ms for AAAA.
  DNS and connection attempts belong to the calling group. A win cancels outstanding work. A partial lookup
  never fills the combined cache. Store the winner before waking the scheduler and close any later success.

## Servers

- If an accept fails after a readiness wake-up, `SocketListener::accept()` backs off (5 ms doubling to 1 s).
  `close()` ends the wait. The timer and close can both fire before the caller resumes. Complete each
  retry's Deferred only once. Rejected: `timeoutOr()` around `awaitClose()`. It would start a child task,
  which a cancelled parent rejects even inside `shield()`.
- `SocketListener::awaitClose()` wakes on close even when nobody is accepting. A server can stop listening while all
  its connection permits are in use.
- Capture the absolute Unix socket path and its filesystem device and inode at bind time. Before closing the stream,
  compare a fresh `lstat()` to skip a path already replaced. Bind and identity capture are separate operations,
  as are the identity check and unlink. Processes sharing a path must serialize replacement with bind and close.
- `SocketListener::listen()` leaves `IPV6_V6ONLY` to the OS so `::` accepts IPv4 and IPv6 on Linux by default.
  `noDelay` is on by default, and the backlog is 511, as in nginx.
- Keep the accept budget at 16 per event loop tick. On a Xeon, raising it to 64 admitted
  4088 new connections in 5 s instead of 15 s. During the first 5 s, p99 for eight clients
  already sending requests rose in all three pairs, from 64.8 to 141.0 ms at the medians.
  The median throughput gain during the burst was 1.38%.

## UDP and DNS

- UDP receives wait for readiness with one receiver per socket. An empty payload is a valid datagram.
  Receive up to 65,535 bytes so a short buffer cannot discard the end of a message.
  Copy the payload before returning it. PHP's recvfrom string retains the entire allocation even for a one-byte message.
  PHP streams omit the IPv6 scope ID from a datagram's sender address. UDP supports peers reachable without a zone ID.
- Use our own DNS stub resolver because `gethostbyname()` and `dns_get_record()` block the event loop.
  A separate `dns` package would create a cycle. The resolver needs sockets and sockets need the resolver.
  Give each query a UDP socket on a random port.
- Trust the recursive server for CNAME chains. Skip owner names in answers and never follow compression pointers.
  A response must match both the query ID and the question (case-insensitive for DNS 0x20).
  Skip stray datagrams and keep waiting.
- Avoid caching negative answers (NXDOMAIN, no records) even though RFC 2308 allows it. In Docker and Kubernetes,
  a service may register after its clients start. A cached “not found” would hide it for minutes.
- Measure each positive answer's TTL from arrival and cap it at one day and by every IN CNAME in its answer
  section. Use the earliest expiry for the combined A and AAAA entry. One answer may age while the other
  query waits. Keep the trailing dot in an absolute cache key (`db.`). Absolute names skip search domains,
  so `db` and `db.` may resolve to different hosts.
- Follow glibc. On SERVFAIL or REFUSED, try the next server. With at least `ndots` dots, try the name as given
  before trying search domains. For shorter names, reverse that order.
- Serialize DNS cache fills by the normalized cache key and check expiry again after acquiring the lock.
  Each lookup runs in its caller. After cancellation, an error or an uncacheable answer, the next waiter retries.
  Rejected: a shared background query. It would need a separate owner so cancelling one caller could leave it running.

## Tests

- A connection that hangs is a listener with `backlog: 1` and a full accept queue: Linux drops the SYNs.
- To test stale stat or realpath entries during Unix socket cleanup, replace the path in another process.
  An in-process rename clears PHP's caches.
- Competing accepts can all wake for one connection. On unshuffled virtual time, the winner accepts it and
  the others wait out the backoff. Repeating this checks the doubling and cap without a wall-clock tolerance.
- Timing tests against the backoff of `SocketListener::accept()` (5 ms doubling) connect in the middle of a long gap
  between its polls: the start of an accept shifts them by tens of milliseconds.
