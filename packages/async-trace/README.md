<!-- #region title -->
# Thesis Async Trace
<!-- #endregion title -->

<!-- #region description -->
Traces async tasks to reveal blocking code, long waits and cancellations.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/async-trace/php)](https://packagist.org/packages/thesis/async-trace)
[![Release](https://img.shields.io/github/v/release/thesis-php/async-trace)](https://github.com/thesis-php/async-trace/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/async-trace/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=async-trace)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/async-trace/src)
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
    $group->task($fetch, label: 'fetch');
}));
```

## Record to a file

Call `startTracing()` at the beginning of a script to record until shutdown.
Keep the returned recording to stop earlier and save the HTML snapshot immediately:

```php
use function Thesis\Async\Trace\startTracing;

$tracing = startTracing();
// Run the tasks to record.
$tracing->stop();
```

Calling `stop()` again has no effect. Each call to `startTracing()` starts a separate recording. Console messages carry its number (for example, `◆ TRACE #2`). Numbers follow the order recordings start within a process.

To record just one callback, wrap the task that starts the application:

```php
use function Thesis\Async\async;
use function Thesis\Async\Trace\trace;

$result = trace(static fn() => async($main));
```

The default HTML path mirrors the entry script under `var/traces/` in the current working directory.
For example, `php .playground/race.php` writes `var/traces/.playground/race.html`. Refresh the same browser tab
after each run. Scripts outside the working directory use their filename. Without a script file, the name is `trace.html`.
Overlapping recordings use separate JSONL files. The last completed export replaces the HTML.
When the recorder creates `var/traces/`, it adds a `.gitignore` containing `*`.

Both `startTracing()` and `trace()` accept the same recording options.
Each non-null argument overrides its environment variable for that recording.

| Argument | Environment variable | Default |
| --- | --- | --- |
| `path` | `THESIS_TRACE_PATH` | `var/traces/` |
| `history` | `THESIS_TRACE_HISTORY` | `false`. Set the variable to `1` to enable history. |
| `mount` | `THESIS_TRACE_MOUNT` | No mapping |

Set `mount` to `/host/project:/workspace` to open console paths and Studio source links on the host.
For example, in Compose run from the project root, use `THESIS_TRACE_MOUNT: "${PWD}:/workspace"`.
The equivalent PHP option is `mount: '/host/project:/workspace'`. With `/host/project` or `/host/project:`,
the recorder uses its working directory at recording start as the second path. Use absolute directories without colons.
An empty string disables mapping. Paths outside the mapped directory keep their original names.
The JSONL and source snippets use the recorded paths.

Relative paths start in the PHP working directory. A trailing slash keeps the entry script’s name and subdirectories.
For example, running `jobs/run.php` with `path: 'logs/'` writes `logs/jobs/run.jsonl` and `logs/jobs/run.html`.
Use `path: 'logs/jobs/run'` to write to that same pair of files from any entry script.
With `history: true`, both names include the same timestamp before the extension, such as
`logs/jobs/run.2026-12-09T14-30-05.html`. Recordings started in the same second get a numeric suffix.
An open failure throws before the callback runs. The callback returns its result or propagates its exception.

Before running the callback, the recorder prints the call site and the absolute path of the JSONL file. When the callback returns or throws,
it saves a standalone HTML snapshot beside the recording and prints its full `file://` URL. The snapshot includes PHP source snippets
for recorded locations under the current working directory, with up to two lines on either side. Open the HTML file
directly or send that file to someone.
On `exit()` or a PHP fatal error, a separate PHP process builds the HTML from the partial JSONL.
At startup and on export failure, the recorder prints the JSONL path used by PHP. If mapping changes that path,
it also prints the host path on a separate line. A successful export prints the HTML URL.
Active recordings share a five-second export deadline at shutdown. At the deadline the recorder stops the child process,
removes the incomplete snapshot and prints the JSONL path. An application that handles `SIGCHLD` can receive it when the child process exits.
If saving the HTML fails, the recorder reports the error to stderr.

> [!TIP]
> Trace Studio initially hides tasks created in a `vendor` directory. Select them in **Tasks** to show them.

Trace Studio opens in **By event** mode, with events spaced evenly in recording order. Choose **By time with compressed waits** to shorten shared waits on the timeline, or **By time** to see their full duration. Switching keeps the selected event, and the browser remembers your choice.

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
| Suspended | `suspended in Thesis\Async\delay() at /app/run.php:12`; a join adds `waiting for #2` |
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
use Thesis\Async\Trace\BlockingRun;
use Thesis\Async\Trace\CancellationTracker;
use Thesis\Async\Trace\CancelOrigin;
use Thesis\Async\Trace\LongWait;
use Thesis\Async\Trace\LongWaitDetector;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

$logReport = static function (
    CancelOrigin|BlockingRun|LongWait $report,
) {
    fwrite(STDERR, $report . "\n");
};
$dispatcher = new Dispatcher([
    new CancellationTracker(),
    new BlockingDetector(ms(50)),
    new LongWaitDetector(sec(5)),
    $logReport,
]);
observe($dispatcher, static fn() => async($main));
```

To log only the calls that wait too long, type the listener parameter as `LongWait`.

```php
$logWait = static function (LongWait $report) {
    fwrite(STDERR, $report->wait . "\n");
};
$dispatcher = new Dispatcher([new LongWaitDetector(sec(5)), $logWait]);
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
{"event":"TaskCreated","taskId":1,"at":"0","parent":null,"daemon":false,"label":"request","limit":null,"location":{"file":"/app/main.php","line":12}}
{"event":"TaskStarted","taskId":1,"at":"0"}
```

| Event | Additional fields |
|---|---|
| `TaskCreated` | `parent` (null for a root), `daemon`, `label` (non-empty string or null), `limit` (timeout in nanoseconds), `location` |
| `TaskStarted` | — |
| `TaskSuspended` | `callSite`, `target` (joined task ID, otherwise null) |
| `TaskResumed` | — |
| `TaskCancellationRequested` | `cause` (`Handle`, `CancelChildren`, `Parent`, `ChildFailure`, `Deadline` or `DaemonsAfterTasks`), `by` |
| `TaskBodyEnded` | `error` |
| `TaskEnded` | `outcome` (`Returned`, `Failed` or `Cancelled`), `error` |

A location contains the full `file` path and `line`. A call site also contains the raw `function` and nullable `class` from the PHP frame. An error contains
`class`, `message`, `file` and `line`. Absent metadata is JSON null. A task can finish its body successfully
and later fail because a child failed. Return values are unavailable in async task events.

### PHP task event codec

`TaskEventCodec::decode()` returns a `Thesis\Async\Event\TaskEvent` or a `Thesis\Async\Trace\Header`.
The event's `at` is a `Time\Duration` measured from the first observed event. `TaskCreated::$limit`
is a nullable duration. Both must fit in PHP's `Time\Duration`.
The JSON field `daemon` maps to `TaskCreated::$isDaemon`.

```php
use Thesis\Async\Event\TaskSuspended;
use Thesis\Async\Trace\TaskEventCodec;
use function Thesis\Time\toNsString;

$event = TaskEventCodec::decode('{"event":"TaskSuspended","taskId":7,"at":"9007199254740993","callSite":null,"target":9}');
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
or invalid field value raises `ValueError`. Task IDs and line numbers must fit a PHP integer.
