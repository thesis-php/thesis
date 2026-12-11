<!-- #region title -->
# Thesis Testo Plugin
<!-- #endregion title -->

<!-- #region description -->
Virtual time and randomized scheduling for Testo.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/testo-plugin/php)](https://packagist.org/packages/thesis/testo-plugin)
[![Release](https://img.shields.io/github/v/release/thesis-php/testo-plugin)](https://github.com/thesis-php/testo-plugin/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/testo-plugin/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=testo-plugin)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/testo-plugin/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dtesto-plugin)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=testo-plugin)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/testo-plugin/)

> This read-only repository mirrors
> [`packages/testo-plugin`](https://github.com/thesis-php/thesis/tree/main/packages/testo-plugin).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

## Installation

```shell
composer require --dev thesis/testo-plugin
```

## Virtual time

`#[VirtualTime]` wraps the test and its hooks in `Thesis\Async\virtualTime()` so timers advance without sleeping.
This test waits a minute on the loop's clock and returns
as soon as the timer fires. [Testo](https://php-testo.github.io/) loads the attribute automatically.
Put it on a class to apply it to every test
in that class.

```php
use Testo\Assert;
use Testo\Test;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\{delay, now};
use function Thesis\Time\sec;

#[Test, VirtualTime]
function timerExpires(): void
{
    $start = now();

    delay(sec(60));

    Assert::equals(now()->sub($start), sec(60));
}
```

Virtual time starts at the current loop time. The test stays in its current context, so an `async()` call from a
top-level test creates a root task.
Streams still use real I/O. Tests in one process share the loop. Finish pending work and release subscriptions in the
test or its teardown hook so callbacks cannot reach the next test.

## Randomized scheduling

By default the loop runs ready work in queue order. `#[RandomizeSchedule]` wraps the test and its hooks in
`Thesis\Async\randomizeSchedule()` to shuffle the tasks, callbacks and fiber resumptions ready at the start of each batch.

Suppose two tasks report upload progress. The displayed percentage should stay at 80 even if the 20% update arrives last.

```php
use Testo\Assert;
use Testo\Test;
use Thesis\TestoPlugin\RandomizeSchedule;
use function Thesis\Async\all;

#[Test, RandomizeSchedule]
function progressNeverGoesBackwards(): void
{
    $displayed = 0;
    $report = static function (int $percent) use (&$displayed) {
        $displayed = max($displayed, $percent);
    };

    all([
        $report(20, ...),
        $report(80, ...),
    ]);

    Assert::same($displayed, 80);
}
```

Try replacing `max($displayed, $percent)` with `$percent`. In queue order the test still passes: 80 arrives last.
When the scheduler runs the 80% update first, the stale update overwrites it and the assertion gets 20.

Randomized scheduling works with either clock. Combine `#[VirtualTime, RandomizeSchedule]` to shuffle ready work
on virtual time. To randomize only some tests in a class, put the attribute on those methods.

> [!TIP]
> A failed randomized test prints `THESIS_SEED=…`. Prefix the test command with that assignment to replay the order
> for the same sequence of ready work. Real I/O can change when work becomes ready.
