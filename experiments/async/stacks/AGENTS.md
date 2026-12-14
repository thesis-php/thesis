# Object ownership experiments

Use main at 28e917d0 with its locked dependencies. Build independent copies with prepare.sh.
Keep production sources, test files and raw series intact. See README.md for the variant names.

- A task owns its children until completion. Keep the parent link weak. Keep each unhandled child
  alive in completion order until its parent acknowledges the error or collects the failures.
- A running worker owns its callback. Release the callback while the task is current, before the
  scoped bindings. Destructors can suspend and throw. Check both timer and Deferred paths in capture.php.
- Cache the callable for the shared worker entry point. In the first trial a fresh first-class callable
  retained about 410 extra bytes per parked worker. Keep the worker function static and clear its task
  before returning it to the idle list.
- A checkpoint already has a queue entry. Keep a distinct Suspension per yield, test interruption
  before a second wait and check cancellation on both sides. Inspect a paused tree with inspect.php.
- The lazy Children object keeps leaves small. See the previous object experiments before removing it.
  Measure the heap of a leaf separately from that of a parent with a single child.
- Avoid promises about GC latency based on counting roots. Compare collector time after a single touch,
  repeated requests, new connections and a full sweep.
- For cancellable waits in anchor, the outer synchronous join holds the workers in SplObjectStorage.
  Only that join owns the storage. The weak links point to the storage. Never leave a worker without
  a strong owner. Transfer ownership back to each wait on exceptional exit. Run ownership.php.
- A wake can be queued before Fiber::throw() interrupts a wait. Detach on every exit. Keep shielded
  and foreign waits separate. Inspect live stacks with ReflectionFiber in a separate process.
- Retaining completed handles in pressure.php triggers automatic collection with zero garbage.
  Compare identical live payloads and an empty background. Measure HTTP independently. The improvement
  for a parked Deferred tree does not predict the pause after a full HTTP sweep.
