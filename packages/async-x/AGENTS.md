# thesis/async-x

## Invariants that must not be broken

- The public API consists of the functions in `src/api.php` and the types `Group`, `Task`, `Cancelled`, `TaskCancelled` and `TimedOut`. Runtime types live in `Internal`.
- A task completes after its body and all its children finish. A nested `task()` belongs to the calling task.
- When the body and ordinary children finish, the owner rejects new children, cancels its daemons and joins them.
- Only the direct parent's `await()` consumes a child's failure for the group. Each waiter still gets the same error.
  The body's failure takes precedence over unhandled child failures, which are ordered by completion.
- Keep each child with an unhandled failure alive while the parent tracks it by object ID. PHP can reuse the ID
  once the child is released and a later failure could overwrite the earlier one.
- Record suppressed failures when the parent finishes, after it has had a chance to handle them.
  Keep direct failures distinct by object identity and preserve both links when nested tasks throw the same objects in reverse order.
- A task may return null. Track body completion separately from the result.
- A zero-delay timer scheduled by a timer callback runs on a later loop iteration.
- Cancellation follows the ownership tree. An interrupted wait checks cancellation before delivering its result.
  A cancelled group rejects new children before registering or scheduling them.
  A cancelled child contributes only real failures, including cleanup errors, to its parent.
- A deadline owns a task subtree and joins its cleanup before reporting expiry or caller cancellation.
- A shield protects only the current task's waits. Cancellation still reaches children and rejects new children.
- `Task::wait()` checks cancellation before running the wait body and after it returns. The body suspends only
  through the supplied suspension. It releases any timer or waiter registration in `finally`. The task clears its
  active suspension even when the fiber is interrupted.
- In {main}, a suspension drives the loop until resumed. A wake marks the wait ready in the same tick.
- Each wait has its own suspension. Its first wake queues the fiber once. Leaving the wait clears the fiber, even if the wake is still queued.
- A queued wake holds only its suspension.
- A suspended task keeps its worker. When the task finishes, the worker returns to the LIFO pool
  if there is room, or exits if the pool is full. The limit applies only to idle workers.

## Decisions

- The loop constant holds a lazy proxy. Reading the constant leaves the poll descriptor unopened until the loop uses its state.
- Keep the experimental runtime independent of `thesis/async` so both packages can run in one process.
- The timer queue gives earlier deadlines higher priority by negating each deadline once on insert.
  SPL compares priorities internally. A PHP comparator costs a call for each comparison in the heap.
  Cancellation releases the callback immediately. The queue removes cancelled entries when they reach the top.
