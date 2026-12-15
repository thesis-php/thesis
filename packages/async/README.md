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

`$task->cancel()` cancels the task and its descendants. `$group->cancelChildren()` cancels all current children
and daemons. The owner can continue and start more work. Awaiting a cancelled task throws `TaskCancelled`.
If cleanup fails, the error takes precedence and fails the group.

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
use function Thesis\Async\synchronized;

$mutex = new Mutex();
synchronized($mutex, $update);
```

For a separate limit per key, use `synchronizedKey()` with a `KeyedMutex` or `KeyedSemaphore`.
`Mutex` extends `Semaphore` with one permit. `KeyedMutex` extends `KeyedSemaphore` with one permit per key.
You can pass either mutex wherever its parent is accepted. PHPStan rejects other subclasses of both semaphores.

Read `$mutex->isLocked` on a `Mutex` or call `$mutex->isLocked($key)` on a `KeyedMutex`.
Both return `true` while any fiber holds the lock, including the caller, or while a waiter has been
granted the lock but has yet to resume.

Checking the state takes no lock. If your code can suspend before acting on the result,
use `synchronized()` or `synchronizedKey()`. Nested calls in the same fiber reuse the lock for the same
mutex and key, even when `isLocked` is `true`.

When a permit needs to outlive a callback, call `acquire()` to get a `Lock`. It takes a free permit without
checking cancellation. If cancellation interrupts the wait, the caller takes no permit.

Any fiber can call `$lock->release()` without waiting. It returns `true` on the first call and `false` on later calls.
The lock also returns the permit when its last reference goes away.

To run an initializer once and share the result with all callers, use `Thesis\Async\Once`.

## Read callbacks

Use `StreamWatcher::onReadable($callback)` for a one-time notification when a stream becomes readable.
If PHP or TLS may already have buffered input, pass `probe: true` to run the callback in the next batch
without waiting for a kernel event. If the probe finds no input, register again without `probe`.

The callback runs between tasks and must not suspend. A watcher allows one pending callback.
Closing the watcher suppresses a pending callback, including a queued probe.
