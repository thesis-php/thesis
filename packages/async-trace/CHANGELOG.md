# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Task suspensions expose the call site with the PHP function and class names.
- Configure both `startTracing()` and `trace()` with `path`, `history`, and `mount`. Each argument overrides its corresponding environment variable (`THESIS_TRACE_PATH`, `THESIS_TRACE_HISTORY`, or `THESIS_TRACE_MOUNT`).
- `startTracing()` returns a `Tracing` handle. Call `$tracing->stop()` to finish early or let shutdown save the snapshot.

- The console and JSONL header identify the file and line that called `startTracing()` or `trace()`. Console messages identify each recording by number and show the JSONL path at startup and on export failure, followed by the host path when it differs.
- The JSONL header gives the wall-clock time of the first event in `startedAt`. Its `$schema` field links to the JSON Schema describing the header and all task events.
- `TaskEventCodec` encodes and decodes task events from `Thesis\Async\Event` directly.
  When decoding a record, catch `JsonException` for invalid JSON and `ValueError` for invalid fields.
- `Thesis\Async\Trace\trace()` writes task events to a file (mirroring the entry script’s path in `./var/traces/` by default, with a timestamp suffix when using `THESIS_TRACE_HISTORY=1`) and saves a standalone HTML snapshot with local PHP source snippets beside the recording. On `exit()` or a PHP fatal error a separate process exports the partial trace, with the JSONL path printed if export fails.
- Trace Studio shows the task timeline, event journal and source pane in one edge-to-edge workspace. The viewer opens standalone HTML snapshots, including recordings stopped before the first event.
- Click outside the settings, help or task selection dialog to close it.
- Settings can clear all saved Studio preferences from browser storage.
- Pinch to zoom and swipe to pan anywhere in the timeline viewport, including below the last task. The horizontal scrollbar spans the plot when zoomed in. Drag the playback cursor anywhere along its vertical line to scrub through events.
- Trace Studio defaults to equally spaced events and remembers the chosen scale: events, time with compressed waits, or elapsed time. Selecting a timeline event reveals its row in the visible part of the journal. Switching scales keeps the selected event. Event ruler ticks follow recording positions as you pan and zoom. All three modes mark task creation with the Thesis elephant, the first run with a play icon and body completion with a flag.
- Filled event icons appear above thin running and waiting lines on every scale. The minimum width of a running span equals its line height. The body completion flag takes the final task outcome’s color when it is known. Overlapping icons follow recording order.
- Task labels in the timeline link to their declaration in the configured editor.
- The Events header links a local HTML snapshot to its sibling recording in the configured editor.
- Recordings open at full zoom range with playback controls and a minimap below the timeline. The minimap marks errors and cancellations on the event scale and shows event density on time scales. Double-click the minimap to restore the full recording after zooming in. Tooltips show keyboard shortcuts.
- Trace Studio remembers the selected playback speed (0.001× to 1×). Space toggles playback after selecting an event, changing speed or using a timeline button.
- Trace Studio labels events, ordinary tasks and daemons with recording-wide references such as `E6`, `T2` and `D5`.
- The Trace Studio task filter initially hides tasks created in a `vendor` directory.
- Trace Studio follows the system colour scheme by default and remembers an explicit day or night theme.
- `JsonWriter` writes each task event from `Thesis\Async\observe()` as a JSON line in format version 0.1.0. Failed writes count as lost lines even when the application throws on stream warnings. Each event carries its task ID in `taskId`. Nanosecond timestamps and timeout limits are decimal strings. Body completion and final task outcome have separate records.
- `TextLog` stores each event as a text line for tests on virtual time, including task labels, join targets and final outcomes. Replaying a recorded failure shows its original exception class.
- `CancellationTracker` reports the request that cancelled a task or its ancestor in a `CancelOrigin`.
- `BlockingDetector` reports code that blocks the event loop past a threshold and records the surrounding waits.
- `LongWaitDetector` reports a wait when it reaches a threshold, while the wait is still pending and its dispatcher is being observed.
