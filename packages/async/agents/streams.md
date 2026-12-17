# Polling streams and signals

## Shared poll context and watcher IDs

- Each loop watcher returns a string ID unique across runs and registration types. Cancelling a stale ID is harmless.
  Stream waits share a native watcher and detach their IDs on readiness. Each signal subscription has its own ID.
- The loop creates one poll context for streams, signals and real timer waits. A timer can wait on the context
  with no watchers. If a signal interrupts the wait, the next tick checks the deadline.
  Stream watchers apply pending changes before polling and when leaving the loop, even if a callback throws.
  The signal pipe opens on the first subscription.

## Readiness, interruption and close

- For readiness waits a `StreamWatcher` keeps only IDs. The loop holds each suspension until readiness or interruption.
  Closing the watcher interrupts its waits in registration order. Keep the first ID outside the table until
  waits overlap. Reuse the first slot only when the table is empty, or a new wait could overtake an older one.
  On PHP 8.6.0 aarch64, the smaller watcher saved 32 bytes before the first wait and 80 bytes
  with one task waiting on each of 512 socket pairs.
- Each loop owns one poll registration per stream. A stream owner closes only its own waits.
  `StreamWatcher` cancels an interrupted wait by ID. Readiness already removes the ID on success.
  Rejected: cancelling the ID in `finally`. Across eight paired runs on PHP 8.6 aarch64, the median time for
  5000 socket-pair echo exchanges rose from 41.5 to 43.2 ms, and from 52.0 to 53.6 ms with a concurrent writer wait.
- On readiness, wake all waits for each triggered direction and clear them before any waiting fiber resumes.
  Cancellation or close can still win before the fiber resumes. Removing an already detached wait leaves
  other waits alone.
- Apply native registration changes from a wake just before polling again or returning to the caller.
  A resumed fiber can reuse the registration. A completed wait in {main} releases it before returning.
  On PHP 8.6 aarch64, detaching ready waits in the loop cut wall time for 5000 socket-pair echo exchanges
  from 28.6 to 27.1 ms, and from 35.9 to 32.7 ms with a concurrent writer wait.
- Wake a single waiting direction directly, including on error or hangup. For several directions check
  the native events in read, write and read-hangup order. Store a lone waiter with its ID and direction.
  Move all three into the waiter table before adding a second waiter. Read the current interest from the native
  watcher when extending it. Keeping a second copy as a nullable event was faster.
  In eight paired series on PHP 8.6 aarch64, using `getWatchedEvents()` instead raised the median time for 5000
  socket-pair echo exchanges from 27.3 to 29.2 ms, and from 33.4 to 34.7 ms with a concurrent writer wait.
- A reader waiting for data consumes it after its wait returns. Cancellation can win after a wake is queued.

## Stream callbacks

- Stream callbacks share the poll registration with waiting fibers. Queue notifications after detaching
  the ready waits. Each subscription owns its callback until delivery or cancellation. The poll ID is
  already gone when the notification runs. Reusing a callback slot could deliver an old event to a new subscriber.
- Register the suspension directly for stream waits. `onReadable()` and `onReadHangUp()` share one pending
  callback per watcher.
  Closing a `StreamWatcher` wakes all its waiting tasks before cancelling the callback. Releasing a capture can throw.
  The returned closure cancels just that subscription. A stale closure cannot cancel the next callback.
- Rejected: standalone functions for stream waits. They would duplicate the methods on `StreamWatcher`
  even for a single wait. Revisit them if skipping the watcher has a measured benefit.
- Rejected: standalone read subscriptions. The socket would have to track its own pending callback and cancel
  it on close. Across 512 Unix socket pairs on PHP 8.6.0 aarch64, a socket with a pending shutdown callback
  and its peer used 3640 bytes of PHP heap with the extra closures, 2496 with the subscription on the watcher
  and 2480 before explicit cancellation. Add a write callback when a caller needs it while its task continues.

## Edge and level notifications on epoll

- On epoll use edge notifications for unbuffered streams and the signal pipe. In PHP 8.6.0 the first
  level-triggered read enables a scan of all watchers on every `Context::wait()`, even after removal.
  With 1024 idle socket pairs on Linux x86_64 a zero-timeout wait took 7.93 µs with level reads,
  0.21 µs with edge reads and 2.37 µs with edge reads after removing one level reader.
- The signal handler writes to a pipe that dispatch drains. Stream waits can leave bytes unread.
  Test the drain by reading the pipe directly. A second edge-triggered poll can be empty while bytes remain.
- Reapply the epoll interest after a wake even when the directions match so the kernel checks again.
  When an owner needs PHP buffer checks, switch the shared registration to level notifications.
  Keep level notifications on other backends.
- Against `dee78d0c` on Linux x86_64 with tracing JIT, one pinned worker served 15,625 GET/s
  over 1024 loopback connections. Median server CPU fell from 53.65 to 35.79 µs per reply.
  With 64-byte TCP echoes at the same rate it fell from 24.89 to 15.14 µs. Both improved in all
  four pairs (two seconds to warm up, five to measure). Actual-send p99 improved in two pairs
  on each workload. With 16 connections, GET CPU changed from 28.46 to 28.05 µs per reply.

## Signal handlers and pending deliveries

- Reject `SIGKILL` and `SIGSTOP` explicitly. The PHP 8.6.0 Linux build can report a successful subscription to either.
- `trapSignals()` subscribes before the callback starts and unsubscribes when it exits. A task can start
  reading later or stop before other tasks finish. Each `foreach` consumes from the same pending signals.
  A waiting receiver takes the signal directly. Keep one pending delivery per number in arrival order.
- Application signal handlers that call async must use `onSignal()`. Calling async
  directly from a `pcntl_signal()` handler is unsupported. The native handler records the signal and wakes the loop.
  The loop dispatches `onSignal()` callbacks between tasks.
  Coalesce repeated subscriptions to the same closure and signal.
- A loop owns its self-pipe and restores the previous handlers and async signal mode on its last release.
  Removing the last handler for a signal discards pending delivery to that subscription.
  Restore the native handler before dropping the last signal callback because its destructor can throw.
- Treat `ERROR_INTERRUPTED` from a poll wait as an interruption. A native signal handler can throw the same
  exception, and the loop handles it the same way.
