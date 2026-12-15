# Measuring event loop steps

Can `BlockingDetector` measure each uninterrupted run directly in the loop? Task events miss work
outside tasks, including timer and signal callbacks.

- Mark the start and end of each fiber run and each loop callback. Identify the running fiber when
  there is one. The start time could also serve as the [heartbeat for stuck runs](endless-runs.md).
- Compare the loop clock with a monotonic wall clock. Preserve deterministic tests under virtual time.
  Check whether `ReflectionFiber` can still give a useful stack after a slow run yields or ends.
  A slow callback may have returned before the detector can inspect it.
- Benchmark with observation off and on. Compare the cost of reading the clock twice per step
  and collecting stacks only for slow runs with the current detector. Measure elapsed time alongside
  Tally instructions and memory.

Check whether the loop can also supply the fibers for a [live task dump](trace.md).
