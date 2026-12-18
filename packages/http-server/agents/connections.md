# HTTP server connections

## Listeners and shutdown

- The server constructor takes the configuration and handler. Bind all endpoints before accepting in `start()`.
  This lets a DI container build the server without opening sockets. The application sees bind failures at startup.
- An integer endpoint in `Config` is a TCP port on `127.0.0.1`. Strings starting with `/` are absolute Unix paths.
  Other strings must be numeric TCP addresses with a port and brackets around IPv6.
  A relative path needs `UnixEndpoint`.
- Both endpoint types own their backlog. TCP owns `reusePort` and `noDelay`. Endpoint settings override
  config defaults for TLS and connection limits. Each listener counts connections separately.
  All listeners share one shutdown deadline. Close them all before joining the serving task.
- Like the AMQP client, the server starts a daemon in the group passed to `start()`. It returns once the daemon
  has started every listener. The owner calls `stop()` from outside request handlers because it waits for every
  active exchange.
- The listener registers each connection before spawning its task so shutdown sees it even before TLS negotiation.
  Start the task with the bound `Connection::serve` method. The connection already holds the socket.
  Keep only a weak reference to the listener so an idle stack cannot reach the other connections.
- Startup failure closes bound listeners, including those whose tasks have yet to start. A successful start has
  entered every listener's run loop, where each listener closes its own listening socket on exit.
  It drains active exchanges on shutdown.
- Each accepted socket occupies one slot until it closes. Shutdown must wake the supervisor even when
  the accept loop is waiting for a slot. That is why it waits on `Net\SocketListener::awaitClose()`.
- Each connection closes its own transport. Follow the [event rules](handlers.md#events-and-logging)
  when reporting subscriber failures.
- The head reader and body decoders share the connection buffer so bytes after a body survive for the next request.
  Each accepted request runs in a fresh exchange. The connection is active until that exchange returns or throws.
  Tests and benchmarks run the same connection loop with an in-memory reader and writer.
- When shutdown starts, the listener calls `stop()` on each connection before returning control to handlers.
  An idle connection closes immediately. An active connection finishes the current exchange.
  Stopping sets its remaining request count to zero. The exchange reads the same request limit
  when deciding which persistence headers to send.

## Peer disconnects

- Use `queue()` for the first disconnect check. TLS may already have buffered bytes without a new kernel event.
  Checking before `Exchange::run()` could take a byte from the body before the exchange creates its decoder.
  The connection cancels the queued check on close. The socket owns the subsequent `onReadHangUp()` subscription,
  which watches for kernel shutdown on epoll or readability on other backends and TLS.
  While the decoder owns the stream, wait for it to finish before queuing another check.
  Keep any pipelined byte for the next head and resume checks at the next exchange.
  Cancel the connection task on EOF or a read failure.
- Rejected: a group and reader daemon per exchange. They roughly halved short GET throughput even for
  synchronous handlers (see [disconnect measurements](../performance.md#peer-disconnect-cancellation)).
  With the lazy scopes in `499def1`, an unused group raised the median in-memory plaintext GET from 3.67 to 5.01 µs.
  A handler can open a group for parallel work that finishes before it returns. A streaming body can
  produce bytes as the server reads it. Revisit per-exchange groups if middleware needs an owned task
  to keep running after the handler returns until the server finishes writing the response.

## Keep-alive and scheduling

- Keep the connection task across idle reads for now. A readiness callback reduced idle heap use,
  but the prototype skipped idle deadlines and two of its three paced runs overran the client
  schedule. See [idle connection GC measurements](../performance.md#cycle-collection-on-idle-http-connections).
- Give other tasks a turn before reading each request head. For a keep-alive socket with an empty buffer and a shared
  deadline queue, let the idle reader yield. When another socket operation is pending, start the idle
  deadline before yielding. This gives the peer time to send its next request while other clients run.
  A lone read starts its deadline after yielding. Use `Socket::read()` in both cases. It tries the socket
  before waiting for readability. A separate `tryRead()` repeats the empty read and EOF check on a miss.
- The keep-alive read can receive a whole head under the idle timeout. Keep bytes after its delimiter
  for the body or next request. Only a head that still needs bytes needs a head timer.
  See [request head reuse](http1.md#request-head-reuse) for the first read and buffer limits.
- Keep-alive has no request count limit by default. This lets busy clients reuse the socket without periodic
  reconnects. The idle timeout still applies between requests. An explicit request limit closes after the last response.

## Socket deadlines

- A timeout on the whole request head includes every fragment. The body idle timeout starts anew on each
  transport read, including reads of chunk framing. A keep-alive wait expires silently before the next request.
- The listener tracks socket operations with the same positive timeout in start order. A keep-alive read and
  a response write can share a timer when their timeouts match. Different durations need separate queues.
- Key each entry by operation. A second write can wait for the same socket while the first still owns it.
  Keep the operation kind in the queue. An expired idle read closes normally so the last response can
  finish reaching the client. An expired write aborts the socket and throws `WriteFailed`.
- Timestamp a write before its immediate attempt. Queue only a write with bytes left, and close the socket
  if cancellation interrupts the rest after a partial write.
- With a zero socket timeout, try the operation immediately. Expire it if it needs to wait. Use `writeSome()`
  for this probe because cancelling a partial `write()` closes the socket before the server can abort it.

## Slow readers

- A completed write means the transport took the bytes. A slow reader can leave the whole remaining
  response in the kernel send queue, even after idle close. When measuring memory, check the server's
  cgroup socket charge alongside PHP heap. Once all writes complete, no write deadline remains.
  See [slow readers and TCP send queues](../performance.md#slow-readers-and-tcp-send-queues).
- Rejected: exposing `TCP_NOTSENT_LOWAT` on `TcpEndpoint` and `Net\SocketListener::listen()` for the Arena workload.
  The Linux network namespace setting gave the same reduction in queued bytes. Revisit the API if
  listeners sharing a namespace need different thresholds.

## Worker placement

- Use `SO_REUSEPORT` for workers that listen on the same TCP port. A separate process
  distributing connections doubled the time to reach a million connections on Arena.
  Check per-worker load as well as connection counts. See
  [the keep-alive measurements](../performance.md#how-much-does-the-keep-alive-connection-split-matter).

- For Arena latency runs record worker CPU masks, time waiting to run and `gc_status()` alongside p99.
  zrk includes time spent behind each connection's send schedule. On two dedicated cores the workers
  could wait seconds in total for CPU without a single GC run. Set affinity in the process launcher.
  See [worker placement](../performance.md#worker-placement-in-latency-1m).
