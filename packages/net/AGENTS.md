# thesis/net

This package provides non-blocking TCP, UDP and Unix sockets, TLS and asynchronous DNS. Every wait goes through
thesis/async, so the task tree controls cancellation. `Socket` implements the thesis/io `Reader`, `Writer`
and `Closer` interfaces. DNS messages use `Buffer` for encoding and decoding.

When fixing `Socket`, check [thesis/io's `Stream`](../io/AGENTS.md) for the same bug.

- Read [socket.md](agents/socket.md) for reads, writes, shutdown, TLS, ext-sockets and tests of these paths.
- Read [connections.md](agents/connections.md) for DNS, UDP, addressing, connecting or importing sockets,
  listening, accepting connections and testing those operations.

## Invariants that must not be broken

- No method takes a timeout or a cancellation. Every wait goes through thesis/async.
  Only DNS has timeouts of its own (`timeoutOr()` per server), because the protocol defines them.
- A wait on a stream goes through the owner's `StreamWatcher`. If another task can close the stream,
  call `StreamWatcher::close()` before `fclose()`. The kernel drops a closed descriptor and the waiting fiber
  would never wake up.
  `Socket` and `Server` take an open stream and clear the stored resource on close.
  After any wait, re-read `$this->stream`. Another task may have closed the stream even if the wait returned true.
- Use `unbuffered: true` for socket read waits and subscriptions. A listener accepts connections, UDP receives
  whole datagrams and connected stream sockets disable PHP read buffering. One buffered read subscription makes PHP 8.6
  scan every watcher on each poll, even after that subscription ends.
- `read()`, `write()` and `accept()` call `Pacer::pace()` (one `Pacer(16)` per socket or server) before they touch
  the stream: it yields for a tick after 16 calls in one tick, so a peer that never pauses, one that reads faster
  than we write (another process on the same host), or a flood of connections does not starve the event loop.
  It yields *before* the operation, so a cancelled read has taken nothing and a cancelled write has sent nothing.

## Decisions

- Use named constructors for sockets and listeners. Separate functions would duplicate the same contracts.
- Keep protocol and file units in the internal objects that represent them. The TTL in
  `Internal\Dns\Response` and `DnsResolver::MAX_TTL` use seconds as on the wire. The timeout in
  `Internal\Dns\SystemConfig` uses seconds as in resolv.conf. Convert to `Duration` on the way out
  (`sec($ttl)`). Other internal times use integer nanoseconds (`Server` backoff, `TcpRace::ATTEMPT_DELAY`).
- Keep `Socket` a final class. Protocol tests use `Socket::pair()` and decorators wrap `Reader` or `Writer`,
  so neither needs a socket interface.

## Tests

- Real sockets over loopback, real time: keep delays at 10–50 ms. `tests/FakeDns.php` is a name server
  (UDP and TCP on one port) answering from `Zone`s, run in daemons of the test's group.
- A port is taken with `Server::listen(..., 0)` in the protocol and on the address it is used on, never found free
  elsewhere and reused: a port the OS picked for UDP or for another address may be held on this one by a TCP
  connection of another test (the same ephemeral range), and the listen fails with "Address in use" now and then.
  `FakeDns` listens on TCP first and binds UDP to its port, trying another port if a UDP socket holds it.
- A stale error is planted with `@trigger_error('unrelated', E_USER_WARNING)` right before the call whose
  `error_clear_last()` it tests: a later suspension lets other fibers replace it.
- A test of leaked sockets counts `get_resources('stream')` with `gc_disable()`: the cycle collector frees
  a forgotten socket some time later, and whether it has run decides the count.
