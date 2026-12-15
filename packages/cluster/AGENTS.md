# Cluster

## Invariants that must not be broken

- The supervisor owns every worker through `Thesis\Process`. Wait for every worker to start its application.
  A failed start releases all listeners and children before the caller retries.
- Identify listeners by their position in the bind list. A worker may open them in any order.
  Report readiness with every bound port in bind order. For port sharing, pass the ports chosen by the
  first worker to the rest.
- Descriptor 3 carries startup, shutdown and close reports. Keep descriptor 4 plus the listener index
  for that listener's TCP sockets only. Run one accept loop per listener so a full queue only stalls that loop.
  A read on a stream carrying descriptors can discard them. A worker at its connection limit must still
  receive the stop request.
- Use `Stream(..., unbuffered: true)` at both ends of the control socket. This plain Unix socket has
  no read filters or TLS. On PHP 8.6.0 with epoll, even one buffered read wait makes the loop scan
  all registrations on every poll for the rest of the context's lifetime, including every idle client.
  See [php-src#25602](https://github.com/php/php-src/issues/25602#issuecomment-7746482127).
- Each new connection goes to one worker for its lifetime. After a handoff the parent closes its own copy
  even when the send fails or is cancelled. Never read application data in the parent.
- Round robin rotates separately on each listener. Least connections counts all listeners together for
  each worker and counts a handoff before sending can suspend. The worker reports each local close once.
  Rotate ties starting after the last assignment. A failed handoff ends the dispatcher and its counters.
- Only least connections runs a report reader per child and a writer inside the worker's `awaitStop()`.
  Batch closes in memory. The socket callback can run in a destructor and must never wait for I/O.
  Send a stop byte in this mode so the worker can still write to descriptor 3 until it cancels its writer.

## Decisions

- Use the same `Net\Acceptor` contract for all policies. Keep protocol handling, TLS, connection limits
  and graceful draining in the worker's server. The cluster has no runtime dependency on HTTP.
- Rejected: forking the process that runs the event loop. Launch a fresh command per worker to avoid
  sharing watchers or other applications' descriptors.
- Pinning is independent of the distribution policy. Use the actual CPU IDs allowed to the process.
- Exercise the worker protocol with Unix socket pairs in the test process as well as real children.
  Coverage and mutation testing only see the code that runs in the test process.
