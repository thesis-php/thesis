# thesis/async

## Vocabulary

- A task runs a body and owns its children. The body is the callable passed by the caller.
  The body can return or throw while the task is still waiting for children.
  Call the task started by `timeout()` a task and its callable the body.
- `Group` is the interface for starting children. `Task` is the handle for awaiting or cancelling the same task.
  Only `Internal\Task` implements these two interfaces.
  A group owns its ordinary children, daemons and nested calls. A call runs the body of
  `async()`, `asyncSettled()`, `timeout()` or `timeoutOr()` and waits for the result before returning to its caller.
- Applications can implement `Awaitable<T>` for their own operations. Return it when callers only need to await the result.
- Awaiting a task delivers its result or throws. Joining a task waits for completion.
  A wait has a suspension. Name the object $suspension. A waiter is the task or fiber that waits. A wake signals that the wait can finish. The loop resumes the waiting fiber.

## Invariants that must not be broken

- Application code calls async from {main} or from code run by async. Calling the API from a user-created
  or externally scheduled fiber is unsupported and can behave unexpectedly. This includes `virtualTime()`.
  Do not design around these callers or preserve their accidental behavior. Tests may drive fibers by hand
  to exercise runtime internals.

- Trace identities belong to tasks. Worker fibers are reused. Report a suspension only when the task yields,
  and report body completion before joining children so observers can measure time spent running.
  Resolve event dispatchers when observations attach or detach so a task only reads the field for its event.
  A task label is a non-empty string or null. When a label comes from an array key, the empty key gives null.
  Remove observations by registration key. The same dispatcher can appear on both sides of another dispatcher.
- Each loop watcher returns a string ID unique across runs and registration types. Cancelling a stale ID is harmless.
  Stream waits share a native watcher and detach their IDs on readiness. Each signal subscription has its own ID.
- Reject SIGKILL and SIGSTOP explicitly. The PHP 8.6.0 Linux build can report a successful subscription to either.
- `trapSignals()` subscribes before the callback starts and unsubscribes when it exits. A task can start
  reading later or stop before other tasks finish. Each `foreach` consumes from the same pending signals.
  A waiting receiver takes the signal directly. Keep one pending delivery per number in arrival order.
- Application signal handlers that call async must use onSignal(). Calling async
  directly from a pcntl_signal() handler is unsupported. The native handler records the signal and wakes the loop.
  The loop dispatches onSignal() callbacks between tasks. Coalesce repeated subscriptions to the same closure and signal.
  A loop owns its self-pipe and restores the previous handlers and async signal mode on its last release.
  Removing the last handler for a signal discards pending delivery to that subscription.
  Restore the native handler before dropping the last signal callback: its destructor can throw.
  Treat ERROR_INTERRUPTED from a poll wait as an interruption. A native signal handler can throw the same
  exception, and the loop handles it the same way.

- `Thesis\Async` contains the public functions split by topic, the event types
  in `Event`, `Group`, `Awaitable`, `Task`, `Service`, `Settled`, `Cancelled`, `TaskCancelled`, `TimedOut`, `Deadlock`,
  `Deferred`, `Channel`, `Pacer`, `FiberLocal`, `ScopedValue` and `StreamWatcher`.
  It also provides `Mutex`, `Semaphore`, `KeyedMutex`, `KeyedSemaphore`, `Lock`, `Once` and `OnceCancelled`.
  The shared runtime lives in `Thesis\Async\Internal`. Keep channel-specific types under `Thesis\Async\Channel`.
  The public types are `Channel\SendResult` and `Channel\Closed`. Only the channel uses `Channel\Internal\Wait`.
- Capture scoped values from the caller when creating a task, including through a borrowed group.
  Skip the caller lookup when the bindings map is empty. On PHP 8.6 aarch64 this cut the time to start
  and join 1024 short tasks without bindings by 5.8% across ten paired runs.
  Release inherited bindings when the task body finishes, even if the task is retained.
  Release task bindings in finally: PHP skips code after catch when it force-closes a suspended worker.
  Release the body while its task and bindings are still active. Its destructor can suspend or throw.
  Record the body failure before releasing bindings so a throwing destructor becomes a suppressed failure.
- A pacer tracks the last tick and its count. Changing clocks preserves the tick and its budget. Tick labels advance from `a` with `str_increment()`. An integer
  would overflow after about 2.15 billion ticks on 32-bit PHP. A resumed caller spends a slot if one is still available.
- Stream callbacks share the poll registration with waiting fibers. Queue notifications after detaching
  the ready waits. Each subscription owns its callback until delivery or cancellation. The poll ID is
  already gone when the notification runs. Reusing a callback slot could deliver an old event to a new subscriber.
- For readiness waits a StreamWatcher keeps only IDs. The loop holds each suspension until readiness or interruption.
  Closing the watcher interrupts its waits in registration order. Keep the first ID outside the table until
  waits overlap. Reuse the first slot only when the table is empty, or a new wait could overtake an older one.
  On PHP 8.6.0 aarch64, the smaller watcher saved 32 bytes before the first wait and 80 bytes
  with one task waiting on each of 512 socket pairs.
- On epoll use edge notifications for unbuffered streams and the signal pipe. In PHP 8.6.0 the first
  level-triggered read enables a scan of all watchers on every Context::wait(), even after removal.
  With 1024 idle socket pairs on Linux x86_64 a zero-timeout wait took 7.93 µs with level reads,
  0.21 µs with edge reads and 2.37 µs with edge reads after removing one level reader.
  The signal handler writes to a pipe that dispatch drains. Stream waits can leave bytes unread.
  Test the drain by reading the pipe directly. A second edge-triggered poll can be empty while bytes remain.
  Reapply the epoll interest after a wake even when the directions match so the kernel checks again.
  When an owner needs PHP buffer checks, switch the shared registration to level notifications.
  Keep level notifications on other backends.
  Against `dee78d0c` on Linux x86_64 with tracing JIT, one pinned worker served 15,625 GET/s
  over 1024 loopback connections. Median server CPU fell from 53.65 to 35.79 µs per reply.
  With 64-byte TCP echoes at the same rate it fell from 24.89 to 15.14 µs. Both improved in all
  four pairs (two seconds to warm up, five to measure). Actual-send p99 improved in two pairs
  on each workload. With 16 connections, GET CPU changed from 28.46 to 28.05 µs per reply.
- Each loop owns one poll registration per stream. A stream owner closes only its own waits.
  StreamWatcher cancels an interrupted wait by ID. Readiness already removes the ID on success.
  Rejected: cancelling the ID in finally. Across eight paired runs on PHP 8.6 aarch64, the median time for
  5000 socket-pair echo exchanges rose from 41.5 to 43.2 ms, and from 52.0 to 53.6 ms with a concurrent writer wait.
  On readiness, wake all waits for each triggered direction and clear them before any waiting fiber resumes. Cancellation or close can still
  win before the fiber resumes. Removing an already detached wait leaves other waits alone.
  Apply native registration changes from a wake just before polling again or returning to the caller.
  A resumed fiber can reuse the registration; a completed wait in {main} releases it before returning.
  On PHP 8.6 aarch64, detaching ready waits in the loop cut wall time for 5000 socket-pair echo exchanges
  from 28.6 to 27.1 ms, and from 35.9 to 32.7 ms with a concurrent writer wait.
  Wake a single waiting direction directly, including on error or hangup. For several directions check
  the native events in read, write and read-hangup order. Store a lone waiter with its ID and direction.
  Move all three into the waiter table before adding a second waiter. Read the current interest from the native
  watcher when extending it. Keeping a second copy as a nullable event was faster:
  in eight paired series on PHP 8.6 aarch64, using getWatchedEvents() instead raised the median time for 5000
  socket-pair echo exchanges from 27.3 to 29.2 ms, and from 33.4 to 34.7 ms with a concurrent writer wait.
- A task completes after its body and all its children finish. The synchronous entry point `async()` returns the body result once its group finishes.
  Only `Group::task()` and `Group::daemon()` expose newly started tasks.
  The task and group share one identity. A copy could start children that the original owner never joins.
- When the body and ordinary children finish, the owner rejects new children, cancels its daemons and joins them.
  Only daemons remain at this point, so the same child cancellation pass handles shutdown.
  Scanning the remaining daemons after each one finishes takes quadratic time.
  Walk the children directly to avoid allocating a closure per request and calling it per child.
- An ordinary child or daemon failure immediately cancels its owner and siblings. Propagate up to the nearest call.
  A failing group rejects new children, including during cleanup. Awaiting a child never consumes its failure.
  Rejected: letting the parent recover if it was already awaiting the child. Changing the schedule alone
  could decide whether the group failed.
- A failed call cancels and joins its remaining work. The caller can catch the error and continue.
  `Internal\Task::settled()` creates a `Settled` on demand after the join. Storing it on every task would
  allocate an extra object even for `async()`. A child can still fail after the body returns.
  Let interruptions escape the join in `asyncSettled()`.
  Catching around `async()` would also capture errors from unrelated loop callbacks at top level.
  Keep the call's error in completion order until the caller resumes. If cancellation or interruption prevents
  delivery, propagate it as a child failure before the caller starts cleanup.
  Treat interrupted calls as ordinary children before joining cleanup. Another interruption can let the caller
  start a new call while the first is still cleaning up. Only the new call can deliver its error to the caller.
- `Children` tracks live tasks, daemons and failures for one owner. Allocate it with the first child.
  On PHP 8.6.0 aarch64 this saved 112 bytes of PHP heap per childless task, both queued and suspended at a checkpoint.
  Release `Children` after collecting failures. A retained task handle otherwise keeps the empty child tables
  and their allocated capacity alive.
- The body's failure takes precedence over child failures. Store child exceptions in completion order.
  Rejected: indexing failures by child object ID. PHP can reuse an ID unless the group retains the finished child.
  A failed task drops its `Cancelled` at completion. Its trace can keep the parent alive through a retained handle.
- The caller holds the root and each group holds its unfinished children. A strong parent link lets the
  cycle collector visit siblings from a single waiting task. Keep the link weak and clear it on completion.
  Shared waiters and application objects can still connect tasks.
- Use `Thesis\Suppressed::combine()` when the parent finishes. Keep direct failures distinct by object identity
  and preserve both links when nested tasks throw the same objects in reverse order.
- Combinators treat a cancellation from a different task tree as an input failure. Compare cancellation by identity.
- Group::cancelChildren() cancels the current children and daemons. The owner can start more work afterwards.
  Registering a new daemon must allow cancellation again, including at owner shutdown.
- Workers in each() and map() serialize iterator access because a generator can suspend while producing an item.
  Release the previous item before pulling the next one because its destructor can suspend.
  Request cancellation before a failed worker unwinds: releasing its current item can suspend and let other workers pull again.
  Reserve each map result before calling the callback so repeated keys follow input order.
- Each input to all(), allSettled(), race() and some() receives its own task’s group. Count its result or
  failure after the task joins its children.
  In race() and some(), shield the worker's call so it can discard a losing input's cleanup error
  after enough inputs succeed. Cancellation still reaches the input. Until there are enough successes,
  keep cleanup errors when a deadline or caller cancellation stops the workers.
- A failed or cancelled task releases its body result before notifying waiters or its parent. Its destructor can
  suspend or fail. Keep a child failure primary and attach any later destructor failure to it.
- A task may return null. Track body completion separately from the result.
- A zero delay yields to other ready tasks. Timer expiry queues the waiting fiber for the loop to resume.
- Cancellation follows the ownership tree. An interrupted wait checks cancellation before delivering its result.
  Each independent cancellation creates its own `Cancelled`. Descendants inherit it so a task can
  recognize its own cancellation by object identity when its body throws.
  A cancelled group rejects new children before registering or scheduling them, except for a timed shield.
  Cancellation alone adds no child failure. Awaiting a cancelled task throws `TaskCancelled` with the
  original `Cancelled` as its cause, even if the body returns. Cleanup errors take precedence and fail the group.
- Children inherit the nearest deadline from their owner. A timed shield starts with its own deadline.
- A deadline owns a task subtree and joins its cleanup before reporting expiry or caller cancellation.
  Only expiry of its own deadline selects the default in `timeoutOr()`. A nested `TimedOut` propagates.
- Keep the constructor of `Cancelled` internal. Its identity belongs to the cancelled tree. Callers can create
  `TaskCancelled`, `OnceCancelled` and `TimedOut` without a cause for tests. The runtime always supplies the original
  cancellation so cleanup can distinguish it from an unrelated failure.
- Register a call's suspension with the child only. Owner cancellation already reaches the child through the task tree.
  Waking the caller on cancellation could let it leave before cleanup finishes.
- Cancel once and join cleanup. If either step throws, propagate the exception even if descendants are still running.
- Plain `shield()` hides the deadline and protects only the current task's waits. Cancellation still reaches
  children. `race()` and `some()` rely on this to stop losing inputs.
- A timed shield ignores parent cancellation and the parent's `cancelChildren()`. Run it on the caller's fiber
  and restore the caller in finally. From {main} it needs a worker. Release the caller's reference to the
  callback before entering the shield so a temporary callable's destructor can wait under the same deadline.
- Check cancellation before and after each cancellable wait, even when the awaited task is already complete.
  After checking caller cancellation, return a completed task's successful result directly.
  On PHP 8.6 aarch64 this cut the time to start and await 1024 short tasks by 6.3% across eight paired runs.
  Delay and await in a fiber register their suspensions directly so a suspended fiber does not retain a callback for that wait.
  Check caller cancellation before subscribing to a wake. Suspension only parks and wakes fibers. The task owns its active wait. Release any subscription that survives a wake when the wait exits.
  The task clears its active suspension even when the fiber is interrupted.
- In {main}, runUntil() checks isDone on the task or suspension itself. A checkpoint passes null for one tick.
  Calling a closure that captures the task makes the whole tree reachable from a possible
  GC root on every tick, even when only one child runs.
  Each batch of ready work gives timers and streams a turn, even when a task completes the current wait.
  Return in the same tick. Work queued by that tick runs in a later batch.
  Skip polling when the loop can continue or return and has no streams, timers or pending watcher updates.
  An unfinished wait with an empty ready queue still enters the poller so it can report a deadlock.
  With no streams and a zero timeout, fire the due timers directly. A positive timeout still needs the poller to sleep.
- Each fiber wait has its own suspension. Its first wake queues the fiber once. Leaving the wait clears the fiber, even if the wake is still queued.
- The outermost task join in {main} owns Loop::$parked. Nested runs share it. Keep this SplObjectStorage
  outside the task tree. Use array access on the static property. Calling offsetSet() or offsetUnset()
  or releasing a local copy can make every stack reachable from a possible GC root.
  Only waits in the task's cancellation slot park their workers there.
  Other suspensions hold the fiber directly. When the owning run ends, return any remaining workers to
  their suspensions. An exception can leave a wait alive beyond that run.
  Pass the awaited task to suspend() for tracing. A suspension need not store the task or the worker table.
  On PHP 8.6.0 aarch64 this saved 96,000 bytes of PHP heap across 3000 tasks waiting on a Deferred.
  Rejected: keeping every fiber on its suspension. With 3000 waiting tasks holding 32 objects each, this
  saved another 230 KiB. After waking one other task the median time for a forced GC rose from 0.14 ms
  to 4.5–4.8 ms across two runs of seven collections each.
- A child may hold a weak reference to its parent's join suspension only when the parent stores it in
  `Task::$suspension`. Shielded waits and call joins through `Loop` skip that slot. Keep those waits
  and foreign waiters strongly referenced until the join ends.
- Channel and semaphore queues advance the array cursor before removing the oldest waiter. Repeatedly searching
  for the first entry scans the holes left by earlier removals and takes quadratic time to drain a backlog.
- Every channel owns a buffer. A zero capacity prevents enqueueing. On PHP 8.6 aarch64 the empty queue added
  about 161 bytes per channel in a batch of 10,000 zero-capacity channels.
- A channel tracks delivery separately from the value. Both null and the shared NULL_SENTINEL object can be sent.
- On a channel, the first wake decides between transfer, close and cancellation. Once a peer takes a value,
  cancellation before the waiting fiber resumes must preserve the completed transfer.
- `Internal\PermitPool` reserves the released permit for its oldest waiter whose wake succeeds.
  If cancellation interrupts that wait after handover, the waiter passes the permit on before leaving.
  Queue suspensions directly and track only the permits handed over. A closure per blocked waiter cost about
  790 KiB for 1024 waiters on PHP 8.6 aarch64.
- Each successful `acquire()` returns a distinct `Lock`. It holds only its `PermitPool` and clears the reference
  before returning the permit. Release never suspends and needs no shield. Rejected: using the pool as the lock.
  Simultaneous holders need independent release state. An old lock must never release a newer holder's permit.
- A permit reserved for a woken waiter stays unavailable. Only returning a permit with no live waiter increments
  `PermitPool::$available`. When all permits are free, remove the pool from `Internal\PermitPools` to break
  the reference cycle. This also covers cancellation after the last handover without a separate waiter count.
- `Mutex::$isLocked` and `KeyedMutex::isLocked()` read `PermitPool::$isLocked`. A reserved permit counts
  as taken throughout handover. Checking an unused key returns false without creating a pool.
  Keep this check on mutexes. With several permits, a semaphore can have both holders and free permits.
- A reader waiting for data consumes it after its wait returns. Cancellation can win after a wake is queued.
- Queue the signalled suspension itself to resume its fiber. If the wait was interrupted, the suspension has
  already cleared its fiber by the time the loop takes it from the queue.
- A checkpoint queues its suspension. The next ready batch marks the wait finished and resumes its fiber.
  A timer that cancels the task before that batch still wins.
- Queue the task itself for its worker. Release the body before completing the task so keeping its handle does not keep the callback alive.
- A suspended task keeps its worker. When the task finishes, the worker returns to the LIFO pool
  if there is room, or exits if the pool is full. Only checkout from the pool assigns the next task. The limit applies only to idle workers.
  Workers can rejoin the pool before the first poll. Successive runs reuse idle workers.
  Share one static entry point in Loop across all workers. Release the task before returning to the idle pool.
- `Internal\Task` owns the map from workers to tasks. Register and remove tasks directly through
  `self::$tasks` with array access. On PHP 8.6.0 x86_64, checking the initialized map with `??=` added
  no possible GC roots. Releasing a local copy added one and can make the collector visit unrelated tasks.
  A scoped value lookup or a deadlock in {main} can precede the first task. Both must work before initialization.

- Internal callback parameters use `\Closure` except in `Task::shield()`, which invokes the callable directly.
  Public functions and `Group` methods accept `callable` and convert it when the runtime requires a closure.

- Only `Cancelled` escaping the callback can reopen a retryable `Once`. A nested `OnceCancelled` is a cached failure.

## Decisions

- Rejected: accepting `Awaitable` alongside `callable` in `timeout()`, `timeoutOr()`, `shield()`, `all()`,
  `allSettled()`, `race()` and `some()`. Pass `$task->await(...)` to make the scope of cancellation explicit.
  A timeout or a lost race cancels the wait. The task stays under its group's control. A shield protects
  only the wait. Accepting both types would also require callers and PHPStan to know which method wins
  when an object implements both `await()` and `__invoke()`.

- Keep synchronization in `Thesis\Async`. The workers in `each()` and `map()` use a mutex to advance a shared iterator,
  and the semaphore waits through the runtime's internal suspension. One package keeps the suspension API private.
  Use concrete classes for in-process synchronization. A distributed lock has different ownership and failure
  modes. A common interface would let a local lock silently replace coordination across processes.

- `Mutex` extends `Semaphore` and `KeyedMutex` extends `KeyedSemaphore`. Each supplies one permit to the parent
  constructor. This lets every semaphore caller accept a mutex without a union type or a separate wrapper.
  Keep `acquire()` and `synchronized()` final. Restrict each parent to its mutex with `@phpstan-sealed`.

- `queue()` schedules a callback in the next ready batch. As with `onTimer()`, it can outlive its group.
  The owner cancels it when closing a resource it uses. A deferred check for buffered input needs no stream
  registration. A zero-delay timer would run during timer processing and change the order of callbacks.
  Clear the callback before invoking it so keeping the cancellation closure cannot retain its captures.

- Keep `Lock` final with an `@internal` constructor. Only a pool issues a lock. A release closure added
  384 bytes per active key on PHP 8.6 aarch64 even when shared by all holders of the same key.
- `PermitPool::synchronized()` returns the permit in `finally` without allocating a `Lock`. Only nested calls
  on the same fiber and pool reuse a permit. Keep the fiber ID until the callback exits, then remove it before
  releasing the permit. A worker can run another task and a suspended fiber must be free to die.
  Rejected: copying a fiber's array of held keys on each nested call. At 1024 nested keys on PHP 8.6 aarch64,
  Tally measured 29.6 MB of peak heap with copies and 1.4 MB with a set of fiber IDs per pool.

- Compute Suspension::$id when a waiter table needs it. On PHP 8.6.0 aarch64, storing it in the constructor
  used 16 extra bytes per live suspension. In eight paired runs it saved about 1% on an already readable
  socket, with no consistent speedup across socket-pair echo and child waits.

- `scope()` selects the current task or Loop before a wait registers. Each suspension wakes its own caller.

- Keep waiter registration explicit in tasks, Deferred and StreamWatcher. Register the suspension directly
  for stream waits. `onReadable()` and `onReadHangUp()` share one pending callback per watcher.
  Closing a StreamWatcher wakes all its waiting tasks before cancelling the callback. Releasing a capture can throw.
  The returned closure cancels just that subscription. A stale closure cannot cancel the next callback.
  Rejected: standalone functions for stream waits. They would duplicate the methods on `StreamWatcher`
  even for a single wait. Revisit them if skipping the watcher has a measured benefit.
  Rejected: standalone read subscriptions. The socket would have to track its own pending callback and cancel
  it on close. Across 512 Unix socket pairs on PHP 8.6.0 aarch64, a socket with a pending shutdown callback
  and its peer used 3640 bytes of PHP heap with the extra closures, 2496 with the subscription on the watcher
  and 2480 before explicit cancellation. Add a write callback when a caller needs it while its task continues.

- Use a Deferred to wake all waiters for a single event. Once shares a fresh completion signal for each
  contended attempt because cancellation may reopen initialization. Revisit public `suspend()` for a concrete use case.

- A producer completes its Deferred exactly once. Duplicate completion is a programming error.
- Deferred owns its pending suspensions until completion or until the caller leaves the wait.

- Revisit `onCancel()` when a caller needs to act on cancellation before its `finally` block runs,
  for example to close a listening socket during a shielded wait. Revisit `isCancelled()` when a caller
  needs to choose what to do after cancellation. Use `throwIfCancelled()` before immediate I/O that must observe
  cancellation without yielding. It respects `shield()`.

- Rejected: a ready queue of callbacks only. On PHP 8.6 aarch64 a closure to start each task
  added 776 bytes per queued task and `$suspension->resumeFiber(...)` added 384 bytes per queued wake.
  In batches of 128, the median paired time rose by 16% for empty tasks and 25% for wakes.

- Keep up to 128 idle workers to limit memory retained after a burst. Compared with a cap of 256,
  this saved 2.05 MiB of PHP memory after 1024 tasks slept together on PHP 8.6 aarch64.
  In a separate run, 80 batches of 256 tasks that each yielded once took 139 ms with 128 idle workers
  and 49 ms with 256.
- The loop creates one poll context for streams, signals and real timer waits. A timer can wait on the context
  with no watchers. If a signal interrupts the wait, the next tick checks the deadline.
  Stream watchers apply pending changes before polling and when leaving the loop, even if a callback throws.
  The signal pipe opens on the first subscription.
- The internal LOOP constant is a lazy proxy for the single Loop that drives all runs.
  Overlapping virtualTime() calls share one clock. Run the body in the caller.
  Count active calls because tasks can exit in any order. The first freezes the clock and the last resumes it
  at the reached reading.
  Both switches preserve pending work and timer deadlines.
- Use SplQueue in both scheduling modes. Outside randomizeSchedule(), process ready work in queue order. Randomize only work ready at the start of the batch.
  A nested tick or an exception must leave the remaining work visible to the loop.
  On PHP 8.6 aarch64, 12 paired runs of 131072 deferred callbacks in batches of 8 and 1024 took
  about 8% longer on the array FIFO than on SplQueue. With seed 42, the array took about 7% less time.
  Inlining the shuffle changed the median paired time by less than 1% in both workloads.
- Only one randomizeSchedule() call can own the loop’s randomizer at a time, on either clock. It shuffles task starts, queued callbacks
  and ready suspensions together at the start of each batch.
- Watchdogs share the timer heap and clock. Track their IDs so a diagnostic timer alone cannot mask deadlock.
- Keep all timers in one heap. Negate each deadline to give earlier deadlines higher priority.
  Rejected: keeping the earliest timer outside the heap. It saved about 0.1 µs when arming and cancelling
  a lone timer on PHP 8.6 aarch64, but added a second registration path with no consistent gain for `timeout()`.
  SPL compares priorities internally. A PHP comparator costs a call for each comparison in the heap.
  The timer heap stores deadlines and IDs. The handler table contains only live timers.
  Remove the handler entry before releasing its last reference. Its destructor can throw or reenter the timer queue.
  Looking up the next timer discards cancelled entries at the top. A live deadline can keep others below it,
  so rebuild a large heap when cancelled entries outnumber live timers. Check once after each expiry batch,
  including when a callback throws.
  The loop gives its timer queue absolute deadlines. For a timer wait, the loop polls for the remaining
  duration on real time. On virtual time it polls with zero timeout and advances the clock to the deadline
  only when the poll found no ready stream or signal.
  Skip the clock read for timer expiry when the heap is empty. Check the heap itself because expiry
  also removes cancelled entries.
  A non-positive delay uses the current time as its deadline and still goes through the timer queue.
  A wait adds a one-shot timer through the loop and cancels its ID in finally.
  Cancelling a timer after it has run or been cancelled is safe.
  Release the expiry handler when the timer fires even if the body is still waiting. The timer queue cannot be cloned because
  its heap and handlers belong together.
  Bound each expiry batch by the number of active timers at its start. On virtual time a callback can
  schedule another timer due at the same instant forever and starve the ready queue.
  Release each expiry handler before firing the next timer. A destructor can cancel that timer.
  A delay passes its suspension directly to the timer. On expiry the queue calls its `wake()` method.
  On PHP 8.6 aarch64 this saved 384 bytes per armed timer in isolation and 448 bytes per sleeping task
  with 1024 concurrent delays. In paired runs it cut wall time per zero delay by 5% with one task
  and 8% with 128 tasks.
