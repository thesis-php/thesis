# thesis/async-trace

The tools around `observe()` of thesis/async. thesis/async keeps only the events, everything built on them
lives here. The format is described in `README.md`.

## Invariants that must not be broken

- The recorder creates `./var/traces/.gitignore` with a single `*` line when it creates its default directory.
  Create the ignore file exclusively so concurrent recorders preserve existing Git rules.

- For wait compression, count a task that emitted TaskBodyEnded as waiting until TaskEnded. Its children may still be running.
- When revealing a journal event, use the part of the journal visible in the browser window. A row inside the journal can still be below the viewport.
- On the event axis, use the same recording indices for ruler labels and grid lines. Zoom changes the tick spacing.
- Color the body completion flag from the same task’s TaskEnded outcome. While awaiting TaskEnded, keep its flag neutral.
- On all three scales, draw event icons above running spans and running spans above waits. Size running spans by their visible duration, with a minimum width equal to the line height. Within each layer, draw later records on top.
- Place the left edge of every timeline event icon at its event coordinate on both scales.
- Trace Studio shows keyboard focus without an extra outline. Use the existing border or text for focus cues.
- Trace Studio in `studio/frontend/` builds one offline HTML file with its scripts, styles, fonts, licenses and demo data.
  Build it with `make -C packages/async-trace/studio build`, and commit `resources/trace.html` with its sources. Composer and Pages ship the same file.
- When the callback returns or throws, the recorder saves a private HTML snapshot with PHP snippets from the working
  directory beside the JSONL. Embedded recordings open before any other source and do not replace the recent file.
- Keep a recording active even when the caller discards the handle. Detach its observer before closing the stream.
- One shutdown handler exports each active JSONL in a separate PHP process and prints the absolute JSONL path if export fails.
  PHP can skip destructors on fatal errors. Exporting in the dying process can exhaust memory and change its exit status.
  A suspended fiber can run its finally block after the shutdown handler, so finishing twice must be safe. Every process closes its own stream. Only the process
  that opened the recording prints the path or saves the snapshot.
  Load HtmlRecording when the first recording opens. Loading it at shutdown can exhaust the remaining memory.
  Active recordings share a five-second shutdown deadline. The parent owns the temporary file and publishes it
  after the worker confirms completion through a private pipe. Composer bootstrap code can print to stdout,
  and ignoring SIGCHLD can discard the child's exit status.
  After renaming the snapshot, unlinking its former path would replace the fatal error in `error_get_last()`.
  A caller's error handler may throw on a closed stderr even under `@`. Reporting must preserve the program's exit.
- Trace Studio serves the bundled HTML at `/`. Each SSE connection replays the selected file from its header
  and buffers incomplete lines. A new recording event clears the browser model before replay.
- Run the Studio model and browser tests with `make -C packages/async-trace/studio test`. The browser opens the shipping HTML.
  Validate a replacement snapshot before stopping the current reader. A failed open leaves the previous recording live.
- Local watching reads the file chosen in the browser's file picker. Advance the byte offset only past a newline:
  one write can end in the middle of a record or a UTF-8 character. Pausing playback keeps the reader active.
- On startup the viewer opens the last saved snapshot. It resumes a watched file when read access is still granted.
  A new permission request needs a click on Resume watching.
- A listener only observes (`observe()` of thesis/async): `JsonWriter` and `TextLog` never throw (a failed write
  is counted in `$lost`), never suspend (a synchronous `fwrite()`, no thesis/io), and keep nothing of an event but
  the first event's loop timestamp. Format errors and task metadata in the listener.
  A tool (`CancellationTracker`) keeps only strings, numbers and `Duration`s, and only of live tasks: a process that
  lives long must not grow with it.
- Event references count every JSONL record after the header, including unknown event types. Keep the visible event index separate.
- Every tool reads the JSON Lines (JSONL) recording, and its schema in `resources/` describes each record.
  Update the schema and the format section of `README.md` together. Before the first release, keep the format version at `0.1.0` and read only the current header.
  Each published format takes the version of the package release that introduced it. Pin its schema URL to that release tag.
  Later releases that keep the same format reuse its version and schema URL.
- JSONL `at` and `limit` are decimal strings of integer nanoseconds: exact and the same on every run
  of virtual time. `at` counts from the first event the writer sees, never from the origin of `Duration`
  (an arbitrary monotonic origin). The wall clock is read once, for `startedAt` of the header,
  from the injected `ClockInterface`, so a test fixes it.
- A writer of the events (`JsonWriter`, `TextLog`) has a listener for every event class of `Thesis\Async\Event`,
  never one of `TaskEvent`: an event added to async in a minor reaches an older async-trace, and the dispatcher
  does not route it to methods of other classes (`takesNoEventOfNewerAsyncItDoesNotKnow`). A new event of async
  gets its method here in the same change: `unheardEvents()` of `tests/helpers.php` reads the `@phpstan-sealed`
  list of `TaskEvent` (PHPStan keeps it complete), and `listensToEveryEventOfAsync` of each writer fails on a class
  the dispatcher does not route to it.
- A writer and a tool are a `Subscriber` of thesis/dispatcher: the listeners are private methods given
  by `yield` in `listeners()`. PHPStan reports one that is not given as unused, and they are not the API
  of the class: a test gives the object to a dispatcher and dispatches the event.
- A tool listens only to the events it needs: `observe()` does not build an event nobody gets, and `TaskSuspended`
  captures a backtrace per wait. `CancellationTracker` never listens to the waits (`listensToNoWaitsAndRuns`).
- A tool reports to the dispatcher of the trace that holds it, the second argument of its listener
  (`onTaskEnded(TaskEnded $event, Dispatcher $dispatcher)`), a class per finding under the sealed `Report`.
  A report holds only formatted values, so its listener may keep it. It is dispatched inside a listener
  of `observe()`, so the rules of that listener are the rules of the listener of the report.
  Rejected: finding the events by the files of `src/Trace/` of async, it guessed classes by the case of a file name,
  and `class_exists()` on `api.php` included it again (composer's PSR-4 uses `include`): a fatal redeclaration.
- The lines of `TextLog` are a public format too, compared by the tests of its users: a change of a line changes
  the table of `README.md` and is a break in `CHANGELOG.md`.
- `TaskEventCodec` encodes and decodes the event classes from async directly. The writer supplies the recording origin.
  Copy task IDs directly from events when encoding. Validate IDs when decoding JSON.
  Decode error metadata as `CapturedError` and preserve its original class name when encoding. HTML and SSE encode their enclosing payload separately.
- Every string encoded by `TaskEventCodec` goes through `JSON_INVALID_UTF8_SUBSTITUTE`: a name, a message and a path come from the user
  and may be any bytes, and an exception from `json_encode()` would break a listener.

## Decisions

- Standalone viewer links can put the path in the URL fragment so the Pages host never receives it. The viewer also accepts
  a `path` query parameter. Both show the path for the browser file picker and take precedence over recent files.

- One package for all the tools of the trace, named `thesis/async-trace`: the trace is of thesis/async alone.
  Its namespace is `Thesis\Async\Trace` so a later move into thesis/async can keep the same imports.
  Rejected: `thesis/trace` (it reads as tracing in general, like OpenTelemetry).
- The header carries the format, version, schema URL, wall-clock start and optional location of the call that started recording. Use the raw URL of the package’s versioned schema file for both the header’s `$schema` and the schema’s `$id`. Write the URL once per trace.
  Rejected: `"v":1` on every line. It lengthens every line to repeat the version of the header line.
- The event is named by the short name of its class (`TaskCreated`), the same as in the PHP API.
- A method per event, given by `listeners()` of a `Subscriber`: each method says what it listens to,
  and the dispatcher routes by the type. The price: an event that the listener does not know is not written,
  and a missing method is found by a test, not by PHPStan. Rejected: `__invoke(Event)` with a `match`
  over the sealed `TaskEvent`, PHPStan would point at a missing arm, but an older async-trace would throw
  `UnhandledMatchError` on a newer event of async; a `default` that skips it hides a missing arm from PHPStan
  (`php.md`). Rejected: `__invoke()` of the union of the known events with a `match`, the same routing
  as the methods with seven classes in one signature.
  Rejected: a fallback listener of `TaskEvent`, it would get the known events too and write them twice.
- The text is made for reading and for comparing in a test, not for parsing: a name or a callee may hold ` in `,
  an error is the short name of its class. A tool reads the JSONL. Task names are PHP literals
  of thesis/formatter (`'fetch user'`), so a name with spaces stays one; the seconds are exact (`1.000000001`),
  not `%g`, which rounds to six digits and would hide an order of events a nanosecond apart.
- A location is `{file, line}` of the full path, not `"file:line"` (a reader would split it, and a path may hold
  `:`) and not `Location::$shortFile` (it depends on the root of the project that writes the trace).
- Reports go to the dispatcher of the trace, among the events: one dispatcher is built for a program, a listener
  takes the reports of its type (`CancelOrigin` alone), and a tool may listen to the reports of another one.
  The price: a report is dispatched before the listeners after the tool get the event that has caused it.
  Rejected: a dispatcher of reports given to the constructor of a tool, two dispatchers to build and one more
  argument per tool. Rejected: a `callable(Report): void`, no routing by type and no `listens()`.
- A report is a noun of what is found (`CancelOrigin`, `BlockingRun`, `LongWait`), never a participle: the events
  of the same dispatcher are participles (`TaskCancellationRequested`). A tool is named by its role: a `Detector` applies
  a threshold, the `Tracker` explains every cancelled scope. Rejected: `Blocked`, which elsewhere means waiting
  (`Thread.State.BLOCKED`, Go's block profile); `Cancellation` and `CancelReason`, next to `Cancelled`,
  `CancelCause`, `Amp\Cancellation` and the field `reason`; `Stall`/`Hang`, synonyms that do not tell the CPU
  from the wait; `Who*` tools; a `Report` suffix, which events do not have either.
- CancellationTracker saves the first observed request passed to a child through Parent, and reports it
  only if TaskEnded carries Outcome::Cancelled. A deadline has no requesting task. A failed cleanup
  takes precedence over cancellation in the final outcome. Unseen task IDs are described as #<id>.
- BlockingDetector measures intervals on the task clock, from TaskStarted or TaskResumed to TaskSuspended
  or TaskBodyEnded. The task can spend arbitrarily long joining children after its body ends.
  Rejected: a second monotonic clock, which tests would have to move independently of virtual time.
- LongWaitDetector arms one watchdog per pending suspension per dispatcher. Duplicate observations of a
  dispatcher share the timer. Resuming or receiving ObserverDetached cancels pending timers. A watchdog
  cannot keep the loop alive by itself. At the threshold, the order of callbacks decides whether to report.
  A threshold beyond the range of the loop clock cannot be reached. Leave the wait unarmed so observing it cannot fail the task.
  Rejected: periodic polling, which wakes an idle loop and reports up to one period late.
- Detectors release per-dispatcher state on final detach. IDs can restart when observation resumes.
- Serialize errors as class, message, file and line. Keep exception objects and stack traces out of reports.
