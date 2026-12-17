# Cancellation, deadlines and combinators

## Cancellation in a task tree

- `Group::cancelChildren()` cancels the current children and daemons. The owner can start more work afterwards.
  Registering a new daemon must allow cancellation again, including at owner shutdown.
- Cancellation follows the ownership tree. An interrupted wait checks cancellation before delivering its result.
  Each independent cancellation creates its own `Cancelled`. Descendants inherit it so a task can
  recognize its own cancellation by object identity when its body throws.
  A cancelled group rejects new children before registering or scheduling them, except for a timed shield.
  Cancellation alone adds no child failure. Awaiting a cancelled task throws `TaskCancelled` with the
  original `Cancelled` as its cause, even if the body returns. Cleanup errors take precedence and fail the group.
- Keep the constructor of `Cancelled` internal. Its identity belongs to the cancelled tree. Callers can create
  `TaskCancelled`, `OnceCancelled` and `TimedOut` without a cause for tests. The runtime always supplies the original
  cancellation so cleanup can distinguish it from an unrelated failure.
- Register a call's suspension with the child only. Owner cancellation already reaches the child through the task tree.
  Waking the caller on cancellation could let it leave before cleanup finishes.
- Cancel once and join cleanup. If either step throws, propagate the exception even if descendants are still running.

## Deadlines and shields

- Children inherit the nearest deadline from their owner. A timed shield starts with its own deadline.
- A deadline owns a task subtree and joins its cleanup before reporting expiry or caller cancellation.
  Only expiry of its own deadline selects the default in `timeoutOr()`. A nested `TimedOut` propagates.
- Plain `shield()` hides the deadline and protects only the current task's waits. Cancellation still reaches
  children. `race()` and `some()` rely on this to stop losing inputs.
- A timed shield ignores parent cancellation and the parent's `cancelChildren()`. Run it on the caller's fiber
  and restore the caller in `finally`. From {main} it needs a worker. Release the caller's reference to the
  callback before entering the shield so a temporary callable's destructor can wait under the same deadline.

## Cancellable waits and immediate I/O

- Check cancellation before and after each cancellable wait, even when the awaited task is already complete.
  After checking caller cancellation, return a completed task's successful result directly.
  On PHP 8.6 aarch64 this cut the time to start and await 1024 short tasks by 6.3% across eight paired runs.
- Delay and await in a fiber register their suspensions directly so a suspended fiber does not retain a callback
  for that wait.
- Check caller cancellation before subscribing to a wake. `Suspension` only parks and wakes fibers.
  The task owns its active wait. Release any subscription that survives a wake when the wait exits.
  The task clears its active suspension even when the fiber is interrupted.
- Revisit `onCancel()` when a caller needs to act on cancellation before its `finally` block runs,
  for example to close a listening socket during a shielded wait. Revisit `isCancelled()` when a caller
  needs to choose what to do after cancellation. Use `throwIfCancelled()` before immediate I/O that must observe
  cancellation without yielding. It respects `shield()`.

## Callables and awaitables

- Rejected: accepting `Awaitable` alongside `callable` in `timeout()`, `timeoutOr()`, `shield()`, `all()`,
  `allSettled()`, `race()` and `some()`. Pass `$task->await(...)` to make the scope of cancellation explicit.
  A timeout or a lost race cancels the wait. The task stays under its group's control. A shield protects
  only the wait. Accepting both types would also require callers and PHPStan to know which method wins
  when an object implements both `await()` and `__invoke()`.

## Parallel iteration, races and cleanup

- Combinators treat a cancellation from a different task tree as an input failure. Compare cancellation by identity.
- Workers in `each()` and `map()` serialize iterator access because a generator can suspend while producing an item.
  Release the previous item before pulling the next one because its destructor can suspend.
  Request cancellation before a failed worker unwinds because releasing its current item can suspend
  and let other workers pull again.
  Reserve each map result before calling the callback so repeated keys follow input order.
- Each input to `all()`, `allSettled()`, `race()` and `some()` receives its own task’s group. Count its result or
  failure after the task joins its children.
  In `race()` and `some()`, shield the worker's call so it can discard a losing input's cleanup error
  after enough inputs succeed. Cancellation still reaches the input. Until there are enough successes,
  keep cleanup errors when a deadline or caller cancellation stops the workers.
