# Task ownership and completion

## Starting children and stopping daemons

- A task completes after its body and all its children finish. The synchronous entry point `async()` returns
  the body result once its group finishes.
  Only `Group::task()` and `Group::daemon()` expose newly started tasks.
  The task and group share one identity. A copy could start children that the original owner never joins.
- When the body and ordinary children finish, the owner rejects new children, cancels its daemons and joins them.
  Only daemons remain at this point, so the same child cancellation pass handles shutdown.
  Scanning the remaining daemons after each one finishes takes quadratic time.
  Walk the children directly to avoid allocating a closure per request and calling it per child.
- `Children` tracks live tasks, daemons and failures for one owner. Allocate it with the first child.
  On PHP 8.6.0 aarch64 this saved 112 bytes of PHP heap per childless task, both queued and suspended at a checkpoint.
  Release `Children` after collecting failures. A retained task handle otherwise keeps the empty child tables
  and their allocated capacity alive.
- The caller holds the root and each group holds its unfinished children. A strong parent link lets the
  cycle collector visit siblings from a single waiting task. Keep the link weak and clear it on completion.
  Shared waiters and application objects can still connect tasks.

## Failures and nested calls

- An ordinary child or daemon failure immediately cancels its owner and siblings. Propagate up to the nearest call.
  A failing group rejects new children, including during cleanup. Awaiting a child never consumes its failure.
  Rejected: letting the parent recover if it was already awaiting the child. Changing the schedule alone
  could decide whether the group failed.
- A failed call cancels and joins its remaining work. The caller can catch the error and continue.
  `Internal\Task::settled()` creates a `Settled` on demand after the join. Storing it on every task would
  allocate an extra object even for `async()`. A child can still fail after the body returns.
  Let interruptions escape the join in `asyncSettled()`.
  Catching around `async()` would also capture errors from unrelated loop callbacks at top level.
- Keep the call's error in completion order until the caller resumes. If cancellation or interruption prevents
  delivery, propagate it as a child failure before the caller starts cleanup.
  Treat interrupted calls as ordinary children before joining cleanup. Another interruption can let the caller
  start a new call while the first is still cleaning up. Only the new call can deliver its error to the caller.
- The body's failure takes precedence over child failures. Store child exceptions in completion order.
  Rejected: indexing failures by child object ID. PHP can reuse an ID unless the group retains the finished child.
  A failed task drops its `Cancelled` at completion. Its trace can keep the parent alive through a retained handle.
- Use `Thesis\Suppressed::combine()` when the parent finishes. Keep direct failures distinct by object identity
  and preserve both links when nested tasks throw the same objects in reverse order.

## Results and join suspensions

- A failed or cancelled task releases its body result before notifying waiters or its parent. Its destructor can
  suspend or fail. Keep a child failure primary and attach any later destructor failure to it.
- A task may return null. Track body completion separately from the result.
- A child may hold a weak reference to its parent's join suspension only when the parent stores it in
  `Task::$suspension`. Shielded waits and call joins through `Loop` skip that slot. Keep those waits
  and foreign waiters strongly referenced until the join ends.

## Scoped values and destructors

- Capture scoped values from the caller when creating a task, including through a borrowed group.
  Skip the caller lookup when the bindings map is empty. On PHP 8.6 aarch64 this cut the time to start
  and join 1024 short tasks without bindings by 5.8% across ten paired runs.
- Release inherited bindings when the task body finishes, even if the task is retained.
  Release task bindings in `finally` because PHP skips code after `catch` when it force-closes a suspended worker.
  Release the body while its task and bindings are still active. Its destructor can suspend or throw.
  Record the body failure before releasing bindings so a throwing destructor becomes a suppressed failure.

## Task events and observers

- Trace identities belong to tasks. Worker fibers are reused. Report a suspension only when the task yields,
  and report body completion before joining children so observers can measure time spent running.
- A task label is a non-empty string or null. When a label comes from an array key, the empty key gives null.
- Resolve event dispatchers when observations attach or detach so a task only reads the field for its event.
  Remove observations by registration key. The same dispatcher can appear on both sides of another dispatcher.
