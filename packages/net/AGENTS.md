# thesis/net

This package provides non-blocking TCP, UDP and Unix sockets, TLS and asynchronous DNS. Every wait goes through
thesis/async, so the task tree controls cancellation. `Socket` implements the thesis/io `Reader`, `Writer`
and `Closer` interfaces. DNS messages use `Buffer` for encoding and decoding.

## Invariants that must not be broken

- No method takes a timeout or a cancellation. Every wait goes through thesis/async.
  Only DNS has timeouts of its own (`timeoutOr()` per server), because the protocol defines them.
- A wait on a stream goes through the owner's `StreamWatcher`. If another task can close the stream,
  call `StreamWatcher::close()` before `fclose()`. The kernel drops a closed descriptor and the waiting fiber
  would never wake up.
  `Socket` and `Server` take an open stream and clear the stored resource on close.
  After any wait, re-read `$this->stream`: it may have been closed meanwhile, even if the wait returned true.
- TLS shutdown can arrive as a TLS record while the TCP connection stays open. Wait for read readiness
  on TLS and confirm shutdown by reading through the TLS stream. Check buffered input before subscribing.
  A caller that defers this check with `queue()` owns its cancellation separately from the socket.
- Let the watcher own the socket's pending shutdown callback. Return its cancellation closure directly.
  Close the stream in `finally`. Releasing an object captured by the callback can throw.
- Read first, wait only on an empty read, never the other way round. TLS keeps decrypted bytes inside OpenSSL
  where the event loop cannot see them, so waiting for readability first would hang with data pending.
  The PHP read buffer is off (`stream_set_read_buffer(0)`) for the same reason and so that `enableTls()` finds
  no plaintext bytes read ahead.
- Use `unbuffered: true` for socket read waits and subscriptions. A listener accepts connections, UDP receives
  whole datagrams and connected stream sockets disable PHP read buffering. One buffered read subscription makes PHP 8.6
  scan every watcher on each poll, even after that subscription ends.
- Every stream gets a context of its own (`stream_context_create()`): without one PHP uses the default context,
  shared by every stream, and `enableTls()` setting options on it leaks them (trusted CAs!) into other connections.
  Accepted sockets share the context of their server: `ServerTls` captures the peer certificate only when the handshake
  requires one (`clientCaFile`), and `Socket::readTlsInfo()` reads it right after the handshake, before any suspension.
  Otherwise the certificate in the shared context may be another connection's.
- A write that has sent a part of its bytes and then fails or is cancelled closes the socket. A write that has sent
  nothing leaves it intact. A pending TLS record is already committed even if PHP reports zero bytes.
  Cancelling `write()` then closes the socket. Cancelling `writeSome()` keeps reads available and rejects later writes.
  A short positive TLS write may already have started the next record. Finish the bounded slice offered to PHP
  before returning from `writeSome()` or handing the socket to another writer. A failed or cancelled handshake closes the socket.
- Writes and half-closes take the same mutex before pacing or touching the socket. `tryWrite()` and
  `enableTls()` check `isLocked` so they cannot overtake a writer that has the lock but has yet to resume.
  After an `fwrite()` that sent nothing, retry with the same bytes. OpenSSL has made a record of them
  and sends it first.
  PHP turns on `SSL_MODE_ACCEPT_MOVING_WRITE_BUFFER` and `SSL_MODE_ENABLE_PARTIAL_WRITE`, so a retry
  can use another buffer or a shorter chunk that holds the record.
- An `fwrite()` that returns 0 *with* an error has failed: OpenSSL reports a broken pipe this way, not as `false`,
  and waiting for writability then would spin forever.
- `tryWrite()` returns zero when a writer holds the socket or the pacer would yield. A positive result
  counts only the bytes accepted by that call. A caller sending the rest owns the partial-write cleanup.
  During or after a TLS handshake, use `write()` or `writeSome()` so it owns the OpenSSL record until the retry.
- `read()`, `write()` and `accept()` call `Pacer::pace()` (one `Pacer(16)` per socket or server) before they touch
  the stream: it yields for a tick after 16 calls in one tick, so a peer that never pauses, one that reads faster
  than we write (another process on the same host), or a flood of connections does not starve the event loop.
  It yields *before* the operation, so a cancelled read has taken nothing and a cancelled write has sent nothing.
- A second `enableTls()` during a handshake is a `LogicException` (`$tlsStarted`): without it the second one
  waits for good and its records mix with those of the first.
- The `isReading` flag is held for the whole `read()`. An overlapping read throws `ConcurrentRead` even when bytes
  have arrived for the pending read. Otherwise an overlapping read could take those bytes and leave the pending
  read waiting.
- One `fread()` asks for at most 1 MiB (`MAX_READ`): PHP allocates the whole length before reading, so a length
  from a header would cost its size in memory before a byte has arrived.
- `Server::accept()` never spins: a failed accept after a readiness wake-up backs off (5 ms doubling to 1 s),
  in a wait that `close()` ends. The timer and close can both fire before the caller resumes. Complete each
  retry's Deferred only once. Rejected: `timeoutOr()` around `awaitClose()`. It would start a child task,
  which a cancelled parent rejects even inside `shield()`.
- `Server::awaitClose()` wakes on close even when nobody is accepting. A server can stop listening while all
  its connection permits are in use.
- A host name never reaches `stream_socket_client()`/`stream_socket_server()`: PHP resolves it with a blocking
  `getaddrinfo()`. `Socket::connect()` resolves through a `HostResolver`, `Server::listen()` takes IP addresses only.
- Import only connected plaintext streams without buffered input. The socket owns the stream from then on.
  Keep the transport flag private to `Socket::create()` so callers can pass a TLS host only for TCP and
  a fallback peer path only for Unix.
- A second connection to a peer uses the selected IP and port and keeps the original TLS host name. For Unix,
  prefer an absolute address reported by the kernel. When the bound name is relative, use the original dial
  path, made absolute before the first wait since the working directory can change before the next connection.
  Use the same connector for `connectPeer()` and an initial connection. It closes the stream if the wait is cancelled.

- UDP receives wait for readiness with one receiver per socket. An empty payload is a valid datagram.
  Receive up to 65,535 bytes so a short buffer cannot discard the end of a message.
  Copy the payload before returning it. PHP's recvfrom string retains the entire allocation even for a one-byte message.
  PHP streams omit the IPv6 scope ID from a datagram's sender address. UDP supports peers reachable without a zone ID.

## Decisions

- Use named constructors for sockets and listeners. Separate functions would duplicate the same contracts.

- Allocate the write mutex only on the first write that can suspend or on half-close. A prototype using
  `Mutex::acquire()` instead of a flag and a channel took 1584 ns instead of 1378 ns for a 64-byte Unix
  socket write and peer read with one writer, and 2702 ns instead of 2932 ns with two writers
  (nine runs on PHP 8.6.0 aarch64 without OPcache). The mutex owns the queue and cancellation during handover.
- Keep streams for TLS. Use optional ext-sockets to read `SO_ERROR` after a failed connect and set
  `SO_LINGER` on TCP abort. A plain read reset has no message since PHP raises none.
- Only `Socket::abort()` asks TCP to discard queued output. A normal close lets the kernel finish sending.
  PHP cannot import an active TLS stream into ext-sockets. Disable crypto only at the point of abort,
  with no further I/O or suspension before close. PHP 8.6 can return false even when the import then succeeds.
- A DNS stub resolver of our own instead of `gethostbyname()`/`dns_get_record()` (they block the event loop).
  It lives here, not in a `dns` package: it needs sockets, and sockets need it. A UDP socket per query (random port).
  Owner names of answers are not checked (CNAME chains are trusted to the recursive server), so compression pointers
  are only skipped, never followed. A response counts only if its id *and* its question match the query
  (case-insensitively: DNS 0x20); a stray datagram is skipped and the wait goes on.
- DNS caches no negative answers (NXDOMAIN, no records), although RFC 2308 allows it: in Docker and Kubernetes
  a service registers after its clients start, and a cached "not found" would hide it for minutes.
  Each positive answer expires from when it arrived, capped at a day and by every IN CNAME in its answer section. The combined A and AAAA entry takes
  the earliest expiry because one query may still be waiting while the other answer ages.
  An absolute name (`db.`) is cached under its trailing dot:
  it skips the search domains, so `db` and `db.` may resolve to different hosts.
- DNS follows glibc: SERVFAIL and REFUSED move to the next server instead of failing the lookup; a name with
  at least `ndots` dots is asked as is first, then with the search domains, a shorter one the other way round.
- Serialize DNS cache fills by the normalized cache key and check expiry again after acquiring the lock.
  Each lookup runs in its caller. After cancellation, an error or an uncacheable answer, the next waiter retries.
  Rejected: a shared background query. It would need a separate owner so cancelling one caller could leave it running.
- The resolver and `Socket::connect()` use `Internal\asciiHost()` (UTS #46, ext-intl) for internationalized names.
  DNS and certificates know only the ASCII form, so the TLS peer name must be that form too.
- `Socket::connect()` tries IPv6 first and has no timeout of its own. Happy Eyeballs limits the delay from a dead
  family to 250 ms instead of a timeout per address. The caller bounds the whole call with `timeout()`.
- Capture the absolute Unix socket path and its filesystem device and inode at bind time. Before closing the stream,
  compare a fresh `lstat()` to skip a path already replaced. Bind and identity capture are separate operations,
  as are the identity check and unlink. Processes sharing a path must serialize replacement with bind and close.
- A numeric IPv6 host uses its unbracketed form as the default TLS peer name. Brackets belong to the endpoint syntax.
- `Server::listen()` leaves `IPV6_V6ONLY` to the OS so `::` accepts IPv4 and IPv6 on Linux by default.
  `noDelay` is on by default, and the backlog is 511, as in nginx.
- `InetAddress::fromString()` requires brackets around IPv6 so the address and port are distinct. The internal parser
  splits PHP stream names at the last colon so it can also read unbracketed IPv6 names returned by PHP.
- Happy Eyeballs starts IPv6 as soon as AAAA yields an address. A positive A answer waits up to 50 ms for AAAA.
  DNS and connection attempts belong to the calling group. A win cancels outstanding work. A partial lookup
  never fills the combined cache. Store the winner before waking the scheduler and close any later success.
- A value of a protocol or a file keeps its unit in the internal object that mirrors it: the TTL of
  `Internal\Dns\Response` and `DnsResolver::MAX_TTL` are seconds as on the wire, the timeout of
  `Internal\Dns\SystemConfig` is seconds as in resolv.conf. They become a `Duration` where they leave it
  (`sec($ttl)`); every other time inside is int nanoseconds (`Server` backoff, `TcpRace::ATTEMPT_DELAY`).
- `Socket` is a final class, not an interface: protocol tests use `Socket::pair()`, decorators wrap `Reader`/`Writer`.
- `enableTls()` is explicit and `accept()` does no handshake: a slow client must not stall the accept loop,
  and plaintext-first protocols need the upgrade anyway.
- TLS context options that are the defaults of PHP are not set: compression is off (`disable_compression`),
  a server picks the cipher in its own order (`honor_cipher_order`).
- `Internal\TlsContext::certificateOptions()` always has `local_pk`, the certificate file if the key is in it:
  a certificate of `SNI_server_certs` without one fails every handshake that picks it.
- Rejected: `ALPN` together with SNI certificates is not refused at construction: PHP loses ALPN only on connections
  that pick an SNI certificate, which degrades to the default protocol instead of failing (documented in README).

- Rejected: importing a plaintext TCP stream into ext-sockets for `socket_recv()` and `socket_send()`,
  then using the original stream for readiness and TLS. Against `d3043d3`, a ready write saved about 56 ns
  in a local TCP control. On the HTTP Arena mix, nine equal-duration pairs returned only 0.19% more responses
  in total, and the last block lost throughput in two of three pairs.
- Rejected: replacing plaintext `fread()` with `stream_socket_recvfrom()`. On Linux with PHP 8.6,
  the latter returned false without a PHP error for both a socket with no bytes ready and a TCP reset.
  The reader needs to distinguish those results to wait or report a failed read.
- Keep the accept budget at 16 per event loop tick. On a Xeon, raising it to 64 admitted
  4088 new connections in 5 s instead of 15 s. During the first 5 s, p99 for eight clients
  already sending requests rose in all three pairs, from 64.8 to 141.0 ms at the medians.
  The median throughput gain during the burst was 1.38%.

## Tests

- Real sockets over loopback, real time: keep delays at 10–50 ms. `tests/FakeDns.php` is a name server
  (UDP and TCP on one port) answering from `Zone`s, run in daemons of the test's group.
- A port is taken with `Server::listen(..., 0)` in the protocol and on the address it is used on, never found free
  elsewhere and reused: a port the OS picked for UDP or for another address may be held on this one by a TCP
  connection of another test (the same ephemeral range), and the listen fails with "Address in use" now and then.
  `FakeDns` listens on TCP first and binds UDP to its port, trying another port if a UDP socket holds it.
- A connection that hangs is a listener with `backlog: 1` and a full accept queue: Linux drops the SYNs.
- Certificates are generated per process by `certificate()` in `tests/helpers.php`: self-signed CAs valid for
  their name, `localhost` and both loopback IP addresses.
- Keep both ends of a `Socket::pair()` or `tcpPair()` in variables: an end that goes out of scope closes,
  and the other sees EOF.
- ClientTls and ServerTls cannot stop at TLS 1.2, so the tests of TLS 1.2 (ciphers, the cipher order, the minimum
  versions) talk to a peer of plain PHP streams in `TlsTest`, polled with `delay()`: a blocking accept or handshake
  would stop the event loop and prevent the async peer from running.
- A stale error is planted with `@trigger_error('unrelated', E_USER_WARNING)` right before the call whose
  `error_clear_last()` it tests: a later suspension lets other fibers replace it.
- A test of leaked sockets counts `get_resources('stream')` with `gc_disable()`: the cycle collector frees
  a forgotten socket some time later, and whether it has run decides the count.
- To test stale stat or realpath entries during Unix socket cleanup, replace the path in another process.
  An in-process rename clears PHP's caches.
- Competing accepts can all wake for one connection. On unshuffled virtual time, the winner accepts it and
  the others wait out the backoff. Repeating this checks the doubling and cap without a wall-clock tolerance.
- Timing tests against the backoff of `Server::accept()` (5 ms doubling) connect in the middle of a long gap
  between its polls: the start of an accept shifts them by tens of milliseconds.
