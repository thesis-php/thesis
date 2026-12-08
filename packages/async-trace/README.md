<!-- #region title -->
# Thesis Async Trace
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/async-trace/php)](https://packagist.org/packages/thesis/async-trace)
[![Release](https://img.shields.io/github/v/release/thesis-php/async-trace)](https://github.com/thesis-php/async-trace/releases)
[![License](https://img.shields.io/packagist/l/thesis/async-trace)](https://github.com/thesis-php/async-trace/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=async-trace)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/async-trace/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dasync-trace)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=async-trace)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/async-trace`](https://github.com/thesis-php/thesis/tree/main/packages/async-trace).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Trace [thesis/async](https://github.com/thesis-php/async) tasks to a stream, collect a text log,
or report cancellations, blocking code and long waits. Requires 64-bit PHP 8.6+.

```shell
composer require thesis/async-trace
```

```php
use Thesis\Async\Trace\JsonWriter;
use Thesis\Async\Group;
use Thesis\Dispatcher;
use function Thesis\Async\async;
use function Thesis\Async\observe;

$writer = new JsonWriter(STDERR);
observe(new Dispatcher([$writer]), static fn() => async(static function (Group $group) use ($fetch) {
    $group->task($fetch, name: 'fetch');
}, name: 'request'));
```

## Record to a file

Call `startTracing()` at the beginning of a script to record until shutdown.
Keep the returned recording to stop earlier and save the HTML snapshot immediately:

```php
use function Thesis\Async\Trace\startTracing;

$recording = startTracing();
// Run the tasks to record.
$recording->stop();
```

Calling `stop()` again has no effect. Each call to `startTracing()` starts a separate recording. Console messages carry its number (for example, `◆ TRACE #2`). Numbers follow the order recordings start within a process.

To record just one callback, wrap the task that starts the application:

```php
use function Thesis\Async\async;
use function Thesis\Async\Trace\trace;

$result = trace(static fn() => async($main), file: 'request.jsonl');
```

The explicit path takes precedence over `THESIS_TRACE_FILE`. With neither set, or with an empty environment
variable, the recorder creates a private file under `./var/traces/` in the current working directory.
When it creates the directory, it adds a `.gitignore` containing `*` and preserves any existing ignore file.
The name gives the start time in PHP’s default time zone, for example `2026-12-04T18-30-05.jsonl`. Recordings started in
the same second get a numeric suffix (`-1`, `-2`, …) when the name is taken. An explicit or configured file is overwritten. Use a separate path per active recorder.
An open failure throws before the callback runs. The callback returns its result or propagates its exception.

Before running the callback, the recorder prints the call site and the absolute path of the JSONL file. When the callback returns or throws,
it saves a standalone HTML snapshot beside the recording and prints its full `file://` URL. The snapshot includes PHP source snippets
for recorded locations under the current working directory. Open `request.html`
directly or send that file to someone. The snapshot replaces the `.jsonl` suffix with `.html`.
For other paths it appends `.html`.
On `exit()` or a PHP fatal error, a separate PHP process builds the HTML from the partial JSONL.
The recorder prints the HTML URL on success. If the exporter cannot start or save the snapshot,
it prints the JSONL path, which you can open through the Trace Studio file picker.
Active recordings share a five-second export deadline at shutdown. At the deadline the recorder stops the exporter,
removes the incomplete snapshot and prints the JSONL path. An application that handles `SIGCHLD` can receive it when the exporter exits.
If saving the HTML fails, the recorder reports the error to stderr.

Trace Studio initially hides tasks created in a `vendor` directory. Select them in **Tasks** to show them.

Trace Studio opens in **By event** mode, with events spaced evenly in recording order. Choose **By time with compressed waits** to shorten shared waits on the timeline, or **By time** to see their full duration. Switching keeps the selected event, and the browser remembers your choice.

### Export a standalone HTML recording

After recording finishes, run:

```sh
php vendor/thesis/async-trace/resources/export.php request.jsonl > request.trace.html
```

Open `request.trace.html` directly or send it to someone. It contains the viewer and a snapshot of the recording.

To include PHP source snippets, run the exporter from the project root with `--with-source` before the recording path.
The Source pane highlights the recorded line for task creation, suspension and errors. The HTML includes up to two
neighbouring lines on either side from local `.php` files under the working directory, as they exist at export time.

### Run Trace Studio over HTTP

From the Thesis monorepo checkout with Composer dependencies installed:

```sh
php packages/async-trace/studio/server/index.php var/traces/request.jsonl
```

Open the printed URL. The server listens on `127.0.0.1:8080` by default and accepts a listen address
as the second argument. Each browser connection reads the recording from the beginning and follows new
complete lines over server-sent events. Reconnecting rebuilds the timeline from the file.

## Writers

`JsonWriter` writes one header and one JSON object per task event. Give it a blocking stream.
It writes synchronously, counts unwritten lines in `$lost` and substitutes invalid UTF-8.
Pass a PSR clock as its second argument to control the header timestamp. Wrap the observation in
`Thesis\Async\virtualTime()` to use virtual time for the events.

`TextLog` collects lines in `$lines` for tests and short programs. Each line starts with exact seconds
since the first event and the task ID, for example `0.125 #1 resumed`. The following examples show the text after the ID.

| Task event | Example |
|---|---|
| Created | `task 'fetch user' (timeout 2s) in #1`, `daemon in #1`, `task in root` |
| Started | `started` |
| Suspended | `suspended in Thesis\Async\delay`; a join adds `waiting for #2` |
| Resumed | `resumed` |
| Cancellation requested | `cancel requested: Handle by #1`, `cancel requested: Deadline` |
| Body ended | `body ended`, `body ended with RuntimeException` |
| Ended | `returned`, `failed with RuntimeException`, `cancelled` |

## Detectors

Give a detector and its report listener to the same dispatcher. Each report is stringable and includes
`$scope` (the task ID), `$what` (its description) and `$at` (a monotonic `Time\Duration` on the loop clock).
A report listener runs synchronously and must not throw or suspend.

```php
use Thesis\Async\Trace\BlockingDetector;
use Thesis\Async\Trace\CancellationTracker;
use Thesis\Async\Trace\LongWaitDetector;
use Thesis\Async\Trace\Report;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

$dispatcher = new Dispatcher([
    new CancellationTracker(),
    new BlockingDetector(ms(50)),
    new LongWaitDetector(sec(5)),
    static function (Report $report) { fwrite(STDERR, $report . "\n"); },
]);
observe($dispatcher, static fn() => async($main));
```

- `CancellationTracker` emits `CancelOrigin` when a task ends cancelled. It follows cancellation passed
  down the task tree to the first observed request. The report gives its `cause`, source ID `by` (nullable)
  and human-readable `reason`. A failure during cleanup produces a failed task outcome.
- `BlockingDetector` emits `BlockingRun` when a task runs **longer than** its threshold between starting
  or resuming and its next suspension or body completion. The report includes `from`, `to` and `duration`.
  Joining children after the body ends is outside that interval. Use `Thesis\Async\block()` to simulate
  blocking work on a virtual clock. A run that never yields or returns cannot emit a report.
- `LongWaitDetector` emits one `LongWait` while a suspension is still pending. Its watchdog runs between
  tasks on the loop clock and does not keep a deadlocked program alive. Resuming or detaching cancels the
  pending watchdog. The report includes the `wait` and elapsed `duration`. At the exact threshold, delivery
  depends on callback order. Direct waits in the main program have no task events.

## JSON Lines format, version 0.1.0

The [JSON Schema for version 0.1.0](https://raw.githubusercontent.com/thesis-php/async-trace/main/resources/trace-0.1.0.schema.json) describes one JSONL line
using Draft 2020-12. The header’s `$schema` field gives the URL of the schema for this version. Its value matches the schema’s `$id`. Each event selects
its definition by `event`. Parse each nonblank line as JSON. Validate the first line against
`#/$defs/Header` and subsequent lines against `#/$defs/Event`, resolving both references
against the schema file. The root accepts a header or an event. To validate a complete recording, check that the first event
starts at zero and timestamps never decrease across events.

The header’s `startedAt` is the wall-clock time of the first event. Its optional `location` identifies the call that started the recording.
Each event's `at` is a decimal string counting nanoseconds since
the first event, starting at `"0"`. A non-null `limit` uses the same encoding. JavaScript readers can use
`BigInt(event.at)` to compare timestamps and subtract them exactly. Each `taskId` identifies a task in the observation. Trace Studio displays task ID 2
as `T2` for an ordinary task or `D2` for a daemon. Both use the recorded ID. Event references follow file order: `E1` is the first event after the header. Count every event, including unknown event types, and skip blank lines. References are local to the recording.

```json
{"format":"thesis/async-trace","version":"0.1.0","$schema":"https://raw.githubusercontent.com/thesis-php/async-trace/main/resources/trace-0.1.0.schema.json","startedAt":"2026-11-17T04:38:36.250000+00:00","location":{"file":"/app/main.php","line":10}}
{"event":"TaskCreated","taskId":1,"at":"0","parent":null,"daemon":false,"name":"request","limit":null,"location":{"file":"/app/main.php","line":12}}
{"event":"TaskStarted","taskId":1,"at":"0"}
```

| Event | Additional fields |
|---|---|
| `TaskCreated` | `parent` (null for a root), `daemon`, `name`, `limit` (timeout in nanoseconds), `location` |
| `TaskStarted` | — |
| `TaskSuspended` | `caller`, `target` (joined task ID, otherwise null) |
| `TaskResumed` | — |
| `TaskCancellationRequested` | `cause` (`Handle`, `CancelChildren`, `Parent`, `ChildFailure`, `Deadline` or `DaemonsAfterTasks`), `by` |
| `TaskBodyEnded` | `error` |
| `TaskEnded` | `outcome` (`Returned`, `Failed` or `Cancelled`), `error` |

A location contains the full `file` path and `line`. A caller also contains `callee`. An error contains
`class`, `message`, `file` and `line`. Absent metadata is JSON null. A task can finish its body successfully
and later fail because a child failed. Return values are unavailable in async task events.

### PHP task event codec

`TaskEventCodec::decode()` returns a `Thesis\Async\Event\TaskEvent` or a `Thesis\Async\Trace\Header`.
The event's `at` is a `Time\Duration` measured from the first observed event. `TaskCreated::$limit`
is a nullable duration. Both must fit in PHP's `Time\Duration`.

```php
use Thesis\Async\Event\TaskSuspended;
use Thesis\Async\Trace\TaskEventCodec;
use function Thesis\Time\toNsString;

$event = TaskEventCodec::decode('{"event":"TaskSuspended","taskId":7,"at":"9007199254740993","caller":null,"target":9}');
if ($event instanceof TaskSuspended) {
    echo "Task {$event->taskId} suspended at ", toNsString($event->at), " ns.";
}

$json = TaskEventCodec::encode($event); // Append "\n" when writing JSONL.
```

When encoding live events, pass the first observed event's time as `firstEventAt:` on every call.
The default is `Thesis\Time\ZERO_DURATION` for events whose timestamps already start at zero.
Decoded failures carry a `Thesis\Async\Trace\CapturedError`. Its `class` property preserves the
original exception class name and its getters return the recorded message, file and line.
Encoding this event again preserves those four fields.
`encode()` replaces invalid UTF-8 in strings with the Unicode replacement character (U+FFFD).

Invalid JSON raises `JsonException`. An unsupported header, unknown event, missing or unexpected field,
or invalid field value raises `InvalidArgumentException`. Task IDs and line numbers must fit a PHP integer.
