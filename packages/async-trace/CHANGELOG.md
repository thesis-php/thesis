# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `Thesis\Async\Trace\trace()` writes task events to a file (a local timestamp and `.ndjson` extension in `./var/traces/` by default) and saves a standalone HTML snapshot with local PHP source snippets beside the recording.
- Trace Studio shows the task timeline, event journal and source pane in one edge-to-edge workspace and remembers the wait compression setting.
- Click outside the settings, help or task selection dialog to close it.
- Settings can clear all saved Studio preferences and the recent file from browser storage.
- Pinch to zoom and swipe to pan anywhere in the timeline viewport, including below the last task. The horizontal scrollbar spans the plot when zoomed in. Drag the playback cursor anywhere along its vertical line to scrub through events.
- Trace Studio defaults to equally spaced events and remembers the chosen scale. Switching scales keeps the selected event. Event ruler ticks follow recording positions as you pan and zoom. Both views mark task creation with a plus, the first run with a play icon and body completion with a flag.
- Overlapping timeline marks follow recording order, with later events and spans drawn on top.
- Task names in the timeline link to their declaration in the configured editor.
- The Events header links a local HTML snapshot to its sibling recording in the configured editor.
- Recordings open at full zoom range with playback controls and a minimap below the timeline. Double-click the minimap to restore the full recording after zooming in. Tooltips show keyboard shortcuts.
- Trace Studio remembers the selected playback speed (0.001× to 1×). Space toggles playback after selecting an event, changing speed or using a timeline button.
- Trace Studio labels events, ordinary tasks and daemons with recording-wide references such as `E6`, `T2` and `D5`.
- The Trace Studio task filter initially hides tasks created in a `vendor` directory.
- Trace Studio follows the system colour scheme by default and remembers an explicit day or night theme.
- Export a completed NDJSON recording as a standalone Trace Studio HTML file, optionally with PHP source snippets.
- `NdjsonWriter` writes each task event from `Thesis\Async\observe()` as a JSON line in format version 2. Each record carries a task ID. Body completion and final task outcome have separate records.
- `TextLog` stores each event as a text line for tests on virtual time, including task names, join targets and final outcomes.
- `CancellationTracker` reports the request that cancelled a task or its ancestor in a `CancelOrigin`.
- `BlockingDetector` reports code that blocks the event loop past a threshold and records the surrounding waits.
- `LongWaitDetector` reports a wait when it reaches a threshold, while the wait is still pending and its dispatcher is being observed.
