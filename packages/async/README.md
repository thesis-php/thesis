<!-- #region title -->
# Thesis Async
<!-- #endregion title -->

<!-- #region description -->
Native structured concurrency for PHP.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/async/php)](https://packagist.org/packages/thesis/async)
[![Release](https://img.shields.io/github/v/release/thesis-php/async)](https://github.com/thesis-php/async/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/async/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=async)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/async/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dasync)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=async)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/async/)

> This read-only repository mirrors
> [`packages/async`](https://github.com/thesis-php/thesis/tree/main/packages/async).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```php
use Thesis\Time\Stopwatch;
use function Thesis\Async\{all, delay};
use function Thesis\Io\stdout;
use function Thesis\Time\{ms, toMs};

$watch = Stopwatch::start();

$log = static fn (string $message, int $color) => $watch->elapsed()
        |> toMs(?, RoundingMode::HalfAwayFromZero)
        |> sprintf("\e[%dm%4d ms %s\e[0m\n", $color, ?, $message)
        |> stdout()->write(...);

all([
    static function () use ($log) {
        for ($i = 0; $i < 3; ++$i) {
            $log("Task #1: {$i}", color: 31);
            delay(ms(1000));
        }
    },
    static function () use ($log) {
        for ($i = 0; $i < 6; ++$i) {
            $log("Task #2: {$i}", color: 34);
            delay(ms(500));
        }
    },
]);
```

![Two tasks print at 1000 ms and 500 ms intervals until both finish.](./assets/async-tasks.gif)

## Installation

```shell
composer require thesis/async
```

[Getting started with async](https://thesis-php.dev/guides/getting-started-with-async/)

## Task failures

If a task started with `$group->task()` or `$group->daemon()` fails, the group cancels its owner and the other
children. This happens even if the owner is already waiting in `await()`. That wait can throw `Cancelled`.
After cleanup, `async()` throws the original failure unless the owner's own body threw another error.
If several tasks fail, pass that exception to
[`Thesis\Suppressed::all($error)`](https://thesis-php.dev/suppressed/#reading-failures)
to read the other child failures in completion order.

To recover from a failure while other work continues, catch it around a nested `async()`, `timeout()` or `timeoutOr()`.
Here a failed recommendations request leaves the order running.

```php
use Thesis\Async\Group;
use function Thesis\Async\async;

[$order, $suggestions] = async(static function (Group $group) {
    $order = $group->task(loadOrder(...));

    try {
        $suggestions = async(loadRecommendations(...));
    } catch (RecommendationsUnavailable) {
        $suggestions = [];
    }

    return [$order->await(), $suggestions];
});
```

At top level, a timer callback can throw the same kind of exception as the operation you're waiting for.
Use `asyncSettled()` to tell them apart. It waits for the whole group and returns a `Settled` with the body's
value or the error from the body or a child. An exception from a loop callback still escapes the call.

```php
use function Thesis\Async\asyncSettled;

$outcome = asyncSettled(loadRecommendations(...), label: 'recommendations');
$suggestions = $outcome->error instanceof RecommendationsUnavailable ? [] : $outcome->get();
```

`get()` returns the value or rethrows the original error. Cancelling the caller interrupts the wait with
`Cancelled`. If the caller's group cancels just the call, `asyncSettled()` throws `TaskCancelled`.

`$task->cancel()` cancels the task and its descendants. `$group->cancelChildren()` cancels all current children
and daemons. The owner can continue and start more work. Awaiting a cancelled task throws `TaskCancelled`.
If cleanup fails, the error takes precedence and fails the group.

### Cancellation and timeouts

`Cancelled` means the current task has observed cancellation. It extends `Error`, so a
`catch (\Exception)` for operation failures lets it through. Use `finally` for cleanup. If you catch
`Throwable` to recover from a failed operation, let cancellation propagate.

- `timeout()` throws `TimedOut` when its deadline cancels the work. The exception carries the requested
  `$timeout`. A failure during cleanup takes precedence.
- `Task::await()` throws `TaskCancelled` for a cancelled task. Outside `shield()`, cancellation of the waiting
  caller takes precedence over an available result.
- `Once::await()` can throw `OnceCancelled` when cancellation interrupted initialization in another caller.

The runtime keeps the original `Cancelled` as the previous exception on these three outcomes.
In tests you can construct them without cancelling a task, for example `new TimedOut(sec(5))`.

Calls such as `async()`, `timeout()` and `allSettled()` also run in child tasks. A group can cancel a call
with `cancelChildren()` and its caller can catch `TaskCancelled`. A shielded caller can also get
`TaskCancelled` because `shield($body)` defers cancellation at the caller's waits while its children still
receive cancellation. Cancelling the whole `allSettled()` call leaves no array of outcomes to return.

An exception thrown directly into a suspended fiber interrupts its wait. This can happen at any suspension.
The exceptions documented on individual operations cover normal use through the task API.

### Cancellation during cleanup

Use `shield($body)` to let the current task wait after cancellation. Cancellation still reaches its children.
To give cleanup its own deadline, use `shield($body, timeout: sec(1))`. This works even if the caller has
already been cancelled. The caller waits for cleanup and keeps its original cancellation.

A timed shield runs a separate task on the caller's fiber. From the main program it starts a worker,
so it inherits `ScopedValue` bindings but has its own `FiberLocal` values. Neither cancelling the parent
nor calling its `cancelChildren()` stops this task. Its own deadline cancels it and its descendants.
Like `timeout()`, it waits for them to finish before throwing `TimedOut`. Code that never yields can
run past the deadline. If the deadline exceeds the range of the loop clock, `TimeException` is thrown
before cleanup starts. At top level, an error from a queued loop callback can also reach the caller.
If cleanup keeps waiting after expiry and no work can wake it, the top-level caller gets `Deadlock`.

## Channels

Share a `Channel` between tasks to pass values in FIFO order. `send()` waits for room and `receive()` waits for
a value. Set the capacity to zero to hand each value directly to a waiting receiver.

Use `trySend()` when the sender cannot wait. Importing `Channel` also lets you refer to `Channel\SendResult`
and `Channel\Closed`.

```php
use Thesis\Async\Channel;

/** @var Channel<string> $jobs */
$jobs = new Channel(capacity: 100);

$status = match ($jobs->trySend($job)) {
    Channel\SendResult::Sent => 'queued',
    Channel\SendResult::Full => 'busy',
    Channel\SendResult::Closed => 'stopped',
};
```

After `close()`, `send()` throws `Channel\Closed`. Receivers drain the buffer before `foreach` ends and
`receive()` throws `Channel\Closed`. If you pass an exception to `close()`, both forms of receiving
throw that exception after draining the buffer.

## Synchronization

Share a `Mutex` between tasks to let one task at a time run a critical section. Use a `Semaphore` to
allow several tasks in at once. Both coordinate tasks that share the same instance in one process.

```php
use Thesis\Async\Mutex;

$mutex = new Mutex();
$mutex->synchronized($update);
```

For a separate limit per key, use `$mutex->synchronized($key, $update)` with a `KeyedMutex` or `KeyedSemaphore`.
`Mutex` extends `Semaphore` with one permit. `KeyedMutex` extends `KeyedSemaphore` with one permit per key.
You can pass either mutex wherever its parent is accepted. PHPStan rejects other subclasses of both semaphores.

Read `$mutex->isLocked` on a `Mutex` or call `$mutex->isLocked($key)` on a `KeyedMutex`.
Both return `true` while any fiber holds the lock, including the caller, or while a waiter has been
granted the lock but has yet to resume.

Checking the state takes no lock. If your code can suspend before acting on the result,
use `synchronized()`. Nested calls in the same fiber reuse the lock for the same
mutex and key, even when `isLocked` is `true`.

When a permit needs to outlive a callback, call `acquire()` to get a `Lock`. It takes a free permit without
checking cancellation. If cancellation interrupts the wait, the caller takes no permit.
At top level a wait throws `Deadlock` if the loop runs out of work. For example, acquiring a mutex
again while holding its only permit can leave the loop with no way to release it.

Any fiber can call `$lock->release()` without waiting. It returns `true` on the first call and `false` on later calls.
The lock also returns the permit when its last reference goes away.

To run an initializer once and share the result with all callers, use `Thesis\Async\Once`.

## Preventing copies

Use `Thesis\Async\NonCopyable` when two copies of a handle could both close the same resource or
finish the same operation. The trait defines final methods for `__clone()`, `__serialize()` and
`__unserialize()`. Each throws `BadMethodCallException`.

## Signals

With ext-pcntl, use `trapSignals()` to keep catching signals while you handle earlier ones.
The callback receives an iterable. Each step waits for the next signal number.

```php
use function Thesis\Async\trapSignals;

trapSignals([SIGHUP, SIGTERM], static function (iterable $signals) {
    foreach ($signals as $signal) {
        if ($signal === SIGTERM) {
            return;
        }

        reloadConfiguration();
    }
});
```

Subscriptions start before the callback runs and end when it returns or throws.
After a `break`, another `foreach` picks up the next unread signal.
Each number can be pending once. Pending signals arrive in the order first received.

## Queued callbacks

Use `Thesis\Async\queue($callback)` to run a callback once between tasks in the next batch of ready work.
The call returns immediately. The callback must not suspend.

```php
use function Thesis\Async\queue;

$cancel = queue($callback);
```

Call `$cancel()` to prevent the callback from starting. Repeated calls and calls after delivery are harmless.
The callback can outlive the task or group that queued it. If it uses a resource, cancel it when closing the resource.

At top level a wait drives the loop. If a queued callback throws, the exception reaches the call running
the loop, for example `checkpoint()` or `delay()`. The call to `queue()` has already returned.

## Timer callbacks

Use `delay($duration)` to pause the current task. Use `onTimer($delay, $callback)` to continue immediately
and run the callback once after the delay. Both use the loop clock.

The callback runs between tasks and must not suspend. Call the closure returned by `onTimer()` to cancel it.
For diagnostic timers, pass `referenced: false` so the timer alone cannot keep the loop waiting.

## Stream readiness

Create a `StreamWatcher` for a non-blocking socket or pipe. Try the read or write first, since PHP or TLS
may already have buffered data. If the operation would block, wait with `$watcher->awaitReadable()` or
`$watcher->awaitWritable()` and try again. Read readiness includes EOF.

Several tasks can share the watcher. Cancelling a task ends only its own wait.
Call `$watcher->close()` before [`fclose()`](https://www.php.net/fclose). Pending and later waits on that watcher
return `false`. Other watchers on the same stream remain independent.

If reads never leave bytes in PHP's stream buffer, use `new StreamWatcher($stream, unbuffered: true)`
to skip buffer checks on epoll. This option leaves the stream's buffering unchanged.

### Read callbacks

Use `awaitReadable()` to wait in the current task or `onReadable()` to run a callback once while the task continues.
For example, cancel a task when a control pipe has input or reaches EOF.

```php
use Thesis\Async\StreamWatcher;

$watcher = new StreamWatcher($pipe);
$unsubscribe = $watcher->onReadable($task->cancel(...));

try {
    $task->await();
} finally {
    $unsubscribe();
}
```

To watch for the peer finishing its writes, use `awaitReadHangUp()` or `onReadHangUp($callback)`.
On backends other than epoll, these wake on readability. Check for unread bytes before treating a wake as EOF.

Each watcher allows one pending callback across `onReadable()` and `onReadHangUp()`.
It runs between tasks, must not suspend and can register the next callback.
Calling the returned closure cancels only this subscription, even after the loop has queued it.
Repeated calls are harmless. Closing the watcher also cancels pending delivery.

If PHP or TLS may have buffered input, check for it before subscribing. Use [`queue()`](#queued-callbacks)
to defer that first check. Closing the watcher leaves callbacks scheduled separately with `queue()` intact.
