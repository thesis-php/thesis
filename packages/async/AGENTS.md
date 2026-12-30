# thesis/async

## Topics

Read each applicable topic before changing or reviewing the runtime or its tests.

- [Task ownership and completion](agents/tasks.md) covers groups and daemons, nested calls, joins,
  failure order, scoped values, task events and observers.
- [Cancellation and combinators](agents/cancellation.md) covers cancellable waits, deadlines, shields,
  `timeout()`, `timeoutOr()`, parallel iteration, races and cleanup.
- [Scheduling and workers](agents/scheduling.md) covers loop ticks, checkpoints, queued callbacks,
  randomized schedules, suspension lifetimes, the worker pool and garbage collection.
- [Timers and virtual time](agents/timers.md) covers delays, watchdogs, timer expiry, clock changes and pacing.
- [Streams and signals](agents/streams.md) covers polling, watcher IDs, readiness waits, stream callbacks,
  epoll and signal delivery.
- [Synchronization and channels](agents/synchronization.md) covers channel transfers, permits, locks,
  `synchronized()`, `Deferred` and `Once`.

## Vocabulary

- A task runs a body and owns its children. The body is the callable passed by the caller.
  The body can return or throw while the task is still waiting for children.
  Call the task started by `timeout()` a task and its callable the body.
- `Group` is the interface for starting children. `Task` is the handle for awaiting or cancelling the same task.
  Only `Internal\Task` implements these two interfaces.
  A group owns its ordinary children, daemons and nested calls. A call runs the body of
  `async()`, `asyncSettled()`, `timeout()` or `timeoutOr()` and waits for the result before returning to its caller.
- Applications can implement `Awaitable<T>` for their own operations.
  Return it when callers only need to await the result.
- Awaiting a task delivers its result or throws. Joining a task waits for completion.
  A wait has a suspension. Name the object `$suspension`. A waiter is the task or fiber that waits.
  A wake signals that the wait can finish. The loop resumes the waiting fiber.

## Runtime boundaries

- Application code calls async from {main} or from code run by async. Calling the API from a user-created
  or externally scheduled fiber is unsupported and can behave unexpectedly. This includes `virtualTime()`.
  Do not design around these callers or preserve their accidental behavior. Tests may drive fibers by hand
  to exercise runtime internals.
- `Thesis\Async` contains the public functions split by topic, the event types
  in `Event`, `Group`, `Awaitable`, `Task`, `Service`, `Settled`, `Cancelled`, `TaskCancelled`, `TimedOut`, `Deadlock`,
  `Deferred`, `Channel`, `Pacer`, `FiberLocal`, `ScopedValue` and `StreamWatcher`.
  It also provides `Mutex`, `Semaphore`, `KeyedMutex`, `KeyedSemaphore`, `Lock`, `Once`, `OnceCancelled`
  and the `NonCopyable` trait.
  The shared runtime lives in `Thesis\Async\Internal`. Keep channel-specific types under `Thesis\Async\Channel`.
  The public types are `Channel\SendResult` and `Channel\Closed`. Only the channel uses `Channel\Internal\Wait`.
- Public functions and `Group` methods accept `callable` and convert it when the runtime requires a closure.
  The exception is `onSignal()`. It needs a `\Closure` because the loop compares handlers by object identity
  to deliver a signal once across repeated subscriptions.
- Use `\Closure` for callbacks the runtime stores or queues. Internal methods that invoke a callback directly,
  such as `Task::shield()` and `PermitPool::synchronized()`, can take `callable`.
- Keep waiter registration explicit in tasks, `Deferred` and `StreamWatcher`.
