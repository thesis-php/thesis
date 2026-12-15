# Tools for async traces

## Replay and tests

1. Export a recording to Perfetto using the Chrome Trace Event format. Give each task a track,
   draw runs and waits as slices and link a cancellation request to its target. Use a virtual-time
   recording as a reproducible example.
2. Build a shared model of live tasks from the events the tools need. Decide whether to expose it
   publicly and whether exporters belong in separate packages.
3. Attach a trace to failed Testo tests. Check that tasks end with their group and that a deadline
   exercise cancels the expected task for the expected reason.
4. Try a text tree or Mermaid diagram for slides. Build a self-contained HTML player only if Perfetto
   cannot show how the tree changes as cancellation spreads.

## Live debugging

- Dump live tasks on a signal or through `/debug/tasks`. Compare walking the tree on demand with
  maintaining it from events. A walk could capture stacks with `ReflectionFiber` without continuous
  recording. Check which names and locations it can recover. A listener attached mid-run needs
  an initial snapshot. A signal processed by the loop cannot diagnose a [stuck run](endless-runs.md).
- For a live `top`, buffer events synchronously and flush them to a non-blocking socket outside
  the listener. Bound the buffer and report dropped events so a slow viewer cannot stall the program.
- To diagnose deadlocks, identify the object each task waits on and who can release it. For cancellation
  across tasks, follow the chain of failures back to the original cause.

## Production

Count live tasks and cancellations by cause. Measure the cost of wait histograms separately.
For OpenTelemetry, try recording task events inside application spans with context carried by
`ScopedValue`. Compare the [loop probe](loop.md) with task events for detecting blocking code.
