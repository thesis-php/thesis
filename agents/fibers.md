# Fibers and the event loop

Read before keeping state per fiber or writing a test that depends on the order of callbacks.
The model of tasks, scopes and cancellation is in `packages/async/README.md`.

## Rules

- Per-fiber state is keyed by `\Fiber::getCurrent()` (and an object of its own for {main}), and the key is
  never kept in a local variable across code that may suspend: the fiber's stack then references the fiber
  itself, a cycle, and a fiber suspended there outlives its last reference, with all it holds, until the cycle
  collector runs. Get the key again every time it is needed, in `finally` too. To test this, start a fiber
  that suspends inside the call, drop it and assert that its `\WeakReference` is null.
- A fiber runs many tasks one after another (the pool of `Internal\Loop`): per-fiber state is gone when the code
  that has set it ends, restored in `finally` as `Scope::run()` and `Context` do, never left for the end of the fiber.
  `bindingInTaskDoesNotLeakIntoNextTaskInSameFiber` checks it for scoped values.
- Since php/php-src#24134 (PHP 8.6 from RC4, the branches of 8.4 and 8.5 after 8.4.16 and 8.5.12), the cycle
  collector does not free an object that holds a suspended fiber of a closure bound to it (php/php-src#25540).
  Our code avoids the shape, but a task of the user may have it (`$this->wait->park()` in a method), and its wait
  holds the event loop: `virtualTime()` releases the loop it drops (`Internal\Loop::release()`), so its descriptors
  close even then (`loopLeftWithFiberOfBoundClosureReleasesWhatItHolds`). Delete the release and this rule once
  a release of PHP has the fix: 8.6.0 does not.
- A fiber suspended with a value (`\Fiber::suspend($object)`) keeps it where the cycle collector does not look
  (PHP 8.6.0): a cycle through the fiber and that object is never freed, even after the caller has dropped
  the value. Suspend without one: `Internal\ContinuationImpl::park()` leaves itself in `Internal\Loop::$parked`
  instead, and `loopGoesAwayWithFiberLeftSuspended` checks it. Worth a report upstream.
- Tests with randomized scheduling cannot rely on the order of work ready in the same tick.
  Compare sets (sort before comparing) or move the events to different times. A failure prints the seed
  for replay with `THESIS_SEED`. When a test needs FIFO, put `#[RandomizeSchedule]` only on methods
  that allow shuffled work.

## Ownership across waits and cycle collection

- Trace strong references in both directions before changing a wait, a task body or a shared registry.
  Include bound closures, method receivers, locals on suspended stacks and callbacks stored by timers.
  A single connection can reach all its peers through its listener or a deadline queue's group.
  Keep ownership with the group or service. Pass a worker only the values it needs while suspended.
  A static closure still retains every captured object. Release temporary references before yielding.
- Use a weak reference only when an independent owner keeps the target alive until wake or cancellation.
  Check the whole path back to a live root. A task and its suspended fiber can form an unreachable cycle.
  Stream and timer waits must keep their fibers alive even in a shield or a user-created fiber. On PHP 8.6
  we saw collection unwind a live task suspended in a required file when its stream held only a weak wait.
  A synchronous join can own the workers of tasks that keep an active wait for cancellation.
  Remove each worker in `finally`. If the join exits early, return the remaining workers to their waits.
  Other waits keep their fibers directly so a cycle with no external owner remains collectible.
  Test collection while suspended, wake, cancellation and release after completion. Drop spare handles first.
- PHP can mark a method receiver as a possible cycle root even when the method returns immediately.
  Releasing a local copy of a shared object can do the same. For example, write to the task map directly
  through its static property. Copying the map into a local and unsetting it on task start or finish
  lets an unrelated task trigger a scan of all the workers.
  Measure the next collection separately from the operation. Zero objects collected can still mean a full
  traversal. Check independent paths through stream watchers, timers, task maps and service registries.
  When investigating scaling, vary the idle population while holding active work fixed. Compare an idle
  tick, one operation on an existing connection and opening a new connection. Keep the measuring task
  independent of the service. Report GC time separately from request latency.
