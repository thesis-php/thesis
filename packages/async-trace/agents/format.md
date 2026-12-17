# Trace formats and writers

## JSON Lines format and schema

- Every tool reads the JSON Lines (JSONL) recording, and its schema in `resources/` describes each record.
  Update the schema and the format section of [README.md](../README.md) together.
- Before the first release, keep the format version at `0.1.0` and read only the current header.
  Each published format takes the version of the package release that introduced it.
  Pin its schema URL to that release tag.
  Later releases that keep the same format reuse its version and schema URL.
- The header carries the format, version, schema URL, wall-clock start and optional location of the call
  that started recording. Use the raw URL of the package’s versioned schema file for both the header’s `$schema`
  and the schema’s `$id`. Write the URL once per trace.
  Rejected: `"v":1` on every line. It lengthens every line to repeat the version of the header line.
- The event is named by the short name of its class (`TaskCreated`), the same as in the PHP API.
- A location is `{file, line}` with the full path. A reader would have to split `"file:line"` even though
  paths can contain `:`. Project-relative paths depend on the root of the project that writes the trace.
- Event references count every JSONL record after the header, including unknown event types.
  Keep the visible event index separate.
- Encode `at` and `limit` as decimal strings of integer nanoseconds to keep them exact and the same on every run
  of virtual time. `at` counts from the first event the writer sees, never from the origin of `Duration`
  (an arbitrary monotonic origin). The wall clock is read once, for `startedAt` of the header,
  from the injected `ClockInterface`, so a test fixes it.

## Encoding and decoding events

- Both writers subscribe to `TaskEvent`. Handle its sealed cases exhaustively in `TaskEventCodec` and `TextLog`
  so PHPStan reports a missing case when async adds an event.
- `TaskEventCodec` encodes and decodes the event classes from async directly. The writer supplies the recording origin.
  Copy task IDs directly from events when encoding. Validate IDs when decoding JSON.
  Decode error metadata as `CapturedError`. Use the recorded class name when encoding the error or displaying it
  in `TextLog`. The HTML exporter encodes its enclosing payload separately.
- Each `TaskEventCodec::encodeTask…()` method builds the complete record for its event in one array literal.
  Repeating `event`, `taskId` and `at` is intentional. Factoring them out would add a helper call
  and an array merge to the encoding path for every event. This decision applies only to record assembly.
- Encode every string in `TaskEventCodec` with `JSON_INVALID_UTF8_SUBSTITUTE`. A user-supplied name, message
  or path may contain any bytes. An exception from `json_encode()` would break a listener.

## Text logs

- The lines of `TextLog` are a public format too. Users compare them in tests. When changing a line,
  update the [README table](../README.md#writers) and record a breaking change in [CHANGELOG.md](../CHANGELOG.md).
- Text is for reading and comparing in tests. A name or callee may contain ` in `, and an error uses only
  its short class name. Tools parse JSONL. Use PHP literals from `thesis/formatter` for task labels
  (`'fetch user'`) to keep a name with spaces together.
- Write exact seconds (`1.000000001`). Using `%g` would round to six digits and hide the order of events
  a nanosecond apart.
