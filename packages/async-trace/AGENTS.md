# thesis/async-trace

`thesis/async` defines the events. `thesis/async-trace` holds all tools built on its `observe()` API.
Use `Thesis\Async\Trace` so a later move into `thesis/async` can keep the same imports.
Rejected: `thesis/trace` suggests general tracing like OpenTelemetry. We trace only `thesis/async`.

## Topics

Read each applicable topic before changing or reviewing the tools or their tests.

- [Recording and HTML export](agents/recording.md) covers `trace()`, `startTracing()`, path mapping,
  file locks, snapshots, shutdown and fatal errors.
- [Trace formats and writers](agents/format.md) covers task events, JSONL, schema versions,
  the codec, `JsonWriter`, `TextLog` and event references. The [README](README.md) describes the public formats.
- [Trace Studio](agents/studio.md) covers the offline viewer, timeline, journal, focus, build and browser tests.

## Listeners

- Listeners of `observe()` only observe. `JsonWriter` and `TextLog` never throw or suspend.
  Count failed writes in `$lost`. Use synchronous `fwrite()` and keep `thesis/io` out of this path.
  Format errors and task metadata in the listener. Keep only the first event's loop timestamp from the events.
- A tool such as `CancellationTracker` keeps only strings, numbers and durations (`Duration`) for live tasks.
  Otherwise memory use would grow over the lifetime of a long-running process.
- Writers and tools implement `Subscriber` from `thesis/dispatcher`. Use private methods as listeners and
  `yield` them in `listeners()`. PHPStan flags omitted methods as unused. Test them by passing the subscriber
  to a dispatcher and dispatching the event. The methods stay out of the public API.
- Listen only to the events a tool needs. `observe()` skips events with no listeners and `TaskSuspended`
  captures a backtrace per wait. `CancellationTracker` never listens to waits (`listensToNoWaitsAndRuns`).

## Reports and dispatch order

- Send reports through the trace's dispatcher, the second argument of the tool's listener
  (`onTaskEnded(TaskEnded $event, Dispatcher $dispatcher)`). Use one stringable class per finding.
  The dispatcher accepts union types, so listeners can select several reports without a shared interface.
  A report holds only formatted values, so its listener may keep it. Serialize errors as class, message, file
  and line. Keep exception objects and stack traces out of reports.
- A report listener runs inside an `observe()` listener and follows the same rules. One dispatcher per program
  routes reports by type (for example, only `CancelOrigin`). A tool can listen to another tool's reports.
  A report reaches its listeners before listeners registered after the tool receive the event that caused it.
  Rejected: passing a report dispatcher to each tool's constructor. This requires two dispatchers and an extra
  argument per tool. Rejected: a single callback lacks routing by type and `listens()`.
- Keep reports beside their detectors and tracker in `Thesis\Async\Trace`.
  Use a noun for the finding (`CancelOrigin`, `BlockingRun`, `LongWait`).
  Events on the same dispatcher use participles (`TaskCancellationRequested`). Name tools by role.
  A `Detector` applies a threshold and the `Tracker` explains every cancelled scope.
  Rejected: `Blocked` means waiting elsewhere (`Thread.State.BLOCKED`, Go's block profile).
  `Cancellation` and `CancelReason` are too close to `Cancelled`, `CancelCause`, `Amp\Cancellation` and the field
  `reason`. `Stall` and `Hang` are synonyms that fail to distinguish CPU use from a wait.
  Avoid `Who*` names and the `Report` suffix. Events have no such suffix either.

## Tracking cancellation, blocking and long waits

- `CancellationTracker` saves the first observed request passed to a child through `Parent` and reports it
  only if `TaskEnded` carries `Outcome::Cancelled`. A deadline has no requesting task. A failed cleanup
  takes precedence over cancellation in the final outcome. Describe unseen task IDs as `#<id>`.
- `BlockingDetector` measures intervals on the task clock, from `TaskStarted` or `TaskResumed` to `TaskSuspended`
  or `TaskBodyEnded`. The task can spend arbitrarily long joining children after its body ends.
  Rejected: a second monotonic clock, which tests would have to move independently of virtual time.
- `LongWaitDetector` arms one watchdog per pending suspension per dispatcher. Duplicate observations of a
  dispatcher share the timer. Resuming or receiving `ObserverDetached` cancels pending timers. A watchdog
  cannot keep the loop alive by itself. At the threshold, the order of callbacks decides whether to report.
  A threshold beyond the range of the loop clock cannot be reached. Leave the wait unarmed so observing it
  cannot fail the task. Rejected: periodic polling, which wakes an idle loop and reports up to one period late.
- Detectors release per-dispatcher state on final detach. IDs can restart when observation resumes.
