# Dispatch experiments

Keep each arm in a separate copy of the exact archived revision. Write measured changes in PHP.
The names in the data refer to the saved source files in variants/. The typed arm is for review.

- A ready callback or a pending task must not be overtaken by a direct wake. Compare order.php.
  The pull prototype also needs interrupt.php and release.php. The package suites do not cover
  the worker context and order of destructors for abandoned successful results.
- Release a worker only at an explicit generator yield outside a shield. Leave arbitrary PHP stacks
  intact. Do not retain the current Fiber or live FiberLocal bindings across that boundary.
  Only the task and its logical context survive. The worker may start a child before resuming the parent.
- A parked continuation stays owned by the outer join. Transfer it back to the task if the join escapes.
  Keep the stream subscription and cancellation live until exactly one wake schedules that task.
  Exercise cancellation before and after a queued notification, GC, deadlines and cleanup.
- Measure idle memory separately from latency, collector time and throughput. Run the census separately.
  Fewer suspended stacks do not imply fewer roots. Full sweeps left more roots in the generator variant.
