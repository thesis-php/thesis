# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

The package was rewritten around a task-based event loop. Start a group with `async()` and children with `Group::task()`.
The runtime provides both `Group` and `Task`. PHPStan rejects other implementations.

### Added

- The package includes runnable examples in `examples/`.

- The `NonCopyable` trait rejects cloning, serialization and unserialization with `BadMethodCallException`.

- Use `asyncSettled()` to get a group's value or failure as a `Settled`. Caller cancellation and errors from
  event loop callbacks still propagate.

- Task suspensions expose the call site with the PHP function and class names.

- Attach a task observer with `attachObserver()` and call the returned closure to detach it.

- Check cancellation without yielding with `throwIfCancelled()`.

- Call `queue()` to run a callback in the next batch of ready work. Call the returned closure to cancel it.
- Schedule a one-shot callback with `onTimer()`. Pass `referenced: false` for diagnostic timers.

- Pass an optional non-empty `$label` to tasks and observe their lifecycle, waits and cancellation with `observe()`.
  Each task event carries `$taskId`. `TaskCreated::$isDaemon` identifies tasks started with `Group::daemon()`.

- Read the nearest deadline with `remaining()` and the expired limit with `TimedOut::$timeout`.
- Construct `TimedOut`, `TaskCancelled` and `OnceCancelled` in tests without a live cancellation.
  `Channel\Closed` and `Deadlock` also have public constructors.

- Cancel a group’s current children and daemons with `Group::cancelChildren()` and continue using the group.
  Awaiting a cancelled task throws `TaskCancelled`. A cleanup error still fails the group.
- Each input to `all()`, `allSettled()`, `race()` and `some()` receives its own task’s `Group`.
- Wait for a quorum with `some()` and process iterables with bounded concurrency using `each()` and `map()`.

- Expose only `await()` by returning a `Task<T>`, `Deferred<T>` or `Once<T>` as `Awaitable<T>`.
- Share an externally supplied value or failure across waiters with `Deferred`. Completing it twice throws `LogicException`.

- Subscribe to catchable Unix signals with `onSignal()`. Wait once with `awaitSignal()` or `awaitShutdownSignal()`,
  or receive repeated signals inside `trapSignals()`.

- Inherit callback bindings in newly created tasks and daemons with `ScopedValue`.
- Bind values to the calling fiber with `FiberLocal`.
- Subscribe once to read readiness with `StreamWatcher::onReadable()` or peer write shutdown with `onReadHangUp()`.
  Call the returned closure to unsubscribe.

- Limit immediate operations per event loop tick with `Pacer::pace()` and its non-suspending counterpart `tryPace()`.

- Exchange values through a bounded FIFO `Channel` or use zero capacity for a rendezvous.
  `trySend()` returns a `Channel\SendResult`. Sending to a closed channel with `send()` throws `Channel\Closed`.

- Run concurrent calls with `all()`, collect a keyed array of `Settled` outcomes with `allSettled()`, or take the first success from a non-empty array of tasks with `race()`.

- Wait for stream readiness with `StreamWatcher::awaitReadable()`, `awaitWritable()` and `awaitReadHangUp()`.
  Closing the watcher ends its pending waits. Pass `unbuffered: true` for streams that never buffer input in PHP.

- Guard a critical section in one process with `Semaphore::synchronized()` or `KeyedSemaphore::synchronized()`.
  Their subclasses `Mutex` and `KeyedMutex` provide one permit.
- Check whether a lock is held or reserved for a waiter with `Mutex::$isLocked` or `KeyedMutex::isLocked($key)`.
- Use `acquire()` to get a `Lock` that any fiber can release without waiting. Dropping the lock releases it too.

- Run a group to completion with `async()`, start children with `Group::task()` and suspend them with `delay()`.
  Check for completion without waiting with `Task::$isDone`.
  An interrupted caller cancels and joins the group. A further interruption can end cleanup early. Waiting from {main} also advances timers and I/O.
- Read additional unhandled task failures with `Thesis\Suppressed::all($error)`.
- Cancel a task and its descendants with `Task::cancel()`. Delays, waits and attempts to start children of a cancelled task observe the request.
  `TaskCancelled` requires the original `Cancelled` as its cause.
- Protect waits during asynchronous cleanup with `shield()`. Pass `timeout:` to give cleanup its own deadline.
- A failing child or daemon cancels its parent and siblings even when the parent is awaiting it.
  Catch failures around `async()`, `timeout()` or `timeoutOr()` to keep the calling group running.
- Start owned background tasks with `Group::daemon()`.
- Yield until the next batch of ready work with `checkpoint()` and bound a task and its descendants with `timeout()`.
  `TimedOut` carries the deadline's original `Cancelled` as its cause.
- Return a default on deadline expiry with `timeoutOr()`.
- Run timers on a shared virtual clock with `virtualTime()` from {main} or an async task.
  Overlapping calls share the clock until the last exits.
- Shuffle ready work on real or virtual time with `randomizeSchedule($body, $seed)`.
- Model blocking work with `block()` on real or virtual time.
- Keep tasks, pending callbacks and remaining timer delays across virtual clock changes.
- Report suspended task locations in `Deadlock`.
- Share lazy initialization with `Once` and optionally retry when cancellation interrupts the callback.
