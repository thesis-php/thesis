# Trace Studio

## Building and testing the offline viewer

- Trace Studio in `studio/frontend/` builds the offline HTML template with its scripts, styles, fonts and licenses.
  Build it with `make -C packages/async-trace/studio build`, and commit `resources/trace.html` with its sources.
- Run the Studio model and browser tests with `make -C packages/async-trace/studio test`. The browser opens a static
  snapshot built from the shipping template.

## Timeline scales and rendering order

- For wait compression, count a task that emitted `TaskBodyEnded` as waiting until `TaskEnded`.
  Its children may still be running.
- On the event axis, use the same recording indices for ruler labels and grid lines. Zoom changes the tick spacing.
- Color the body completion flag from the same task’s `TaskEnded` outcome. Keep it neutral until that event arrives.
- On all three scales, draw event icons above running spans and running spans above waits.
  Size running spans by their visible duration, with a minimum width equal to the line height.
  Within each layer, draw later records on top.
- On both the event and time axes, place the left edge of every timeline event icon at its event coordinate.
- On time scales, events for one task at the same timestamp share a marker group.

## Journal and keyboard navigation

- When revealing a journal event, use the part of the journal visible in the browser window.
  A row inside the journal can still be below the viewport.
- For event references, follow the [JSONL record order](format.md). For source links and tooltips,
  follow the [recording's path map](recording.md).
- Trace Studio shows keyboard focus without an extra outline. Use the existing border or text for focus cues.
