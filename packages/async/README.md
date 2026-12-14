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
