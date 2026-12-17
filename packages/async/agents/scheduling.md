# Scheduling and worker fibers

## Running the loop from {main}

- In {main}, `runUntil()` checks `isDone` on the task or suspension itself. A checkpoint passes null for one tick.
  Calling a closure that captures the task makes the whole tree reachable from a possible
  GC root on every tick, even when only one child runs.
- Each batch of ready work gives timers and streams a turn, even when a task completes the current wait.
  Return in the same tick. Work queued by that tick runs in a later batch.
- Skip polling when the loop can continue or return and has no streams, timers or pending watcher updates.
  An unfinished wait with an empty ready queue still enters the poller so it can report a deadlock.
  With no streams and a zero timeout, fire the due timers directly. A positive timeout still needs the poller to sleep.

## Ready batches and callback order

- Queue the signalled suspension itself to resume its fiber. If the wait was interrupted, the suspension has
  already cleared its fiber by the time the loop takes it from the queue.
- A checkpoint queues its suspension. The next ready batch marks the wait finished and resumes its fiber.
  A timer that cancels the task before that batch still wins.
- Queue the task itself for its worker. Release the body before completing the task so keeping its handle
  does not keep the callback alive.
- `queue()` schedules a callback in the next ready batch. As with `onTimer()`, it can outlive its group.
  The owner cancels it when closing a resource it uses. A deferred check for buffered input needs no stream
  registration. A zero-delay timer would run during timer processing and change the order of callbacks.
  Clear the callback before invoking it so keeping the cancellation closure cannot retain its captures.
- Rejected: a ready queue of callbacks only. On PHP 8.6 aarch64 a closure to start each task
  added 776 bytes per queued task and `$suspension->resumeFiber(...)` added 384 bytes per queued wake.
  In batches of 128, the median paired time rose by 16% for empty tasks and 25% for wakes.
- Use `SplQueue` in both scheduling modes. Outside `randomizeSchedule()`, process ready work in queue order.
  Randomize only work ready at the start of the batch.
  A nested tick or an exception must leave the remaining work visible to the loop.
  On PHP 8.6 aarch64, 12 paired runs of 131072 deferred callbacks in batches of 8 and 1024 took
  about 8% longer on the array FIFO than on `SplQueue`. With seed 42, the array took about 7% less time.
  Inlining the shuffle changed the median paired time by less than 1% in both workloads.
- Only one `randomizeSchedule()` call can own the loop’s randomizer at a time, on either clock.
  It shuffles task starts, queued callbacks and ready suspensions together at the start of each batch.

## Suspending and waking a fiber

- `scope()` selects the current task or `Loop` before a wait registers. Each suspension wakes its own caller.
- Each fiber wait has its own suspension. Its first wake queues the fiber once.
  Leaving the wait clears the fiber, even if the wake is still queued.
- The outermost task join in {main} owns `Loop::$parked`. Nested runs share it. Keep this `SplObjectStorage`
  outside the task tree. Use array access on the static property. Calling `offsetSet()` or `offsetUnset()`
  or releasing a local copy can make every stack reachable from a possible GC root.
- Only waits in the task's cancellation slot park their workers in `Loop::$parked`.
  Other suspensions hold the fiber directly. When the owning run ends, return any remaining workers to
  their suspensions. An exception can leave a wait alive beyond that run.
- Pass the awaited task to `suspend()` for tracing. A suspension need not store the task or the worker table.
  On PHP 8.6.0 aarch64 this saved 96,000 bytes of PHP heap across 3000 tasks waiting on a `Deferred`.
  Rejected: keeping every fiber on its suspension. With 3000 waiting tasks holding 32 objects each, this
  saved another 230 KiB. After waking one other task the median time for a forced GC rose from 0.14 ms
  to 4.5–4.8 ms across two runs of seven collections each.
- Compute `Suspension::$id` when a waiter table needs it. On PHP 8.6.0 aarch64, storing it in the constructor
  used 16 extra bytes per live suspension. In eight paired runs it saved about 1% on an already readable
  socket, with no consistent speedup across socket-pair echo and child waits.

## Assigning and reusing workers

- A suspended task keeps its worker. When the task finishes, the worker returns to the LIFO pool
  if there is room, or exits if the pool is full. Only checkout from the pool assigns the next task.
  The limit applies only to idle workers.
  Workers can rejoin the pool before the first poll. Successive runs reuse idle workers.
  Share one static entry point in `Loop` across all workers. Release the task before returning to the idle pool.
- `Internal\Task` owns the map from workers to tasks. Register and remove tasks directly through
  `self::$tasks` with array access. On PHP 8.6.0 x86_64, checking the initialized map with `??=` added
  no possible GC roots. Releasing a local copy added one and can make the collector visit unrelated tasks.
  A scoped value lookup or a deadlock in {main} can precede the first task. Both must work before initialization.
- Keep up to 128 idle workers to limit memory retained after a burst. Compared with a cap of 256,
  this saved 2.05 MiB of PHP memory after 1024 tasks slept together on PHP 8.6 aarch64.
  In a separate run, 80 batches of 256 tasks that each yielded once took 139 ms with 128 idle workers
  and 49 ms with 256.
