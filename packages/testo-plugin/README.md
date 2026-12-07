<!-- #region title -->
# Thesis Testo Plugin
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/testo-plugin/php)](https://packagist.org/packages/thesis/testo-plugin)
[![Release](https://img.shields.io/github/v/release/thesis-php/testo-plugin)](https://github.com/thesis-php/testo-plugin/releases)
[![License](https://img.shields.io/packagist/l/thesis/testo-plugin)](https://github.com/thesis-php/testo-plugin/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://codecov.io/gh/thesis-php/thesis/branch/main/graph/badge.svg?component=testo-plugin)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/testo-plugin/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dtesto-plugin)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=testo-plugin)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/testo-plugin`](https://github.com/thesis-php/thesis/tree/main/packages/testo-plugin).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

[Testo](https://github.com/php-testo/testo) plugins for code that uses Thesis packages.

## Installation

```shell
composer require --dev thesis/testo-plugin
```

Requires PHP 8.6+.

## The event loop and virtual time

For an async test, import the attribute from `Thesis\TestoPlugin`.
`#[EventLoop]` runs the test and its hooks in `Thesis\Async\async()` on the real clock.
`#[VirtualTime]` starts at the current async loop time and supports replay with `THESIS_SEED`.
Capture `$start = now()` before the operation and compare `now()->sub($start)` with the expected duration.
Tests in the same process share the loop. A deferred callback left by one test can run during the next test.
Finish pending work and release subscriptions in the test or its teardown hook.
Use `#[VirtualTime(shuffle: false)]` for FIFO order. A method attribute overrides the class or suite clock.
For a whole suite, register `EventLoopPlugin` or `VirtualTimePlugin` from the same package.

## PHP errors

PHP only prints a warning, a notice or a deprecation, and the test passes. `PhpErrorsPlugin` throws one
as `ErrorException` where it happens, in the test and in the tasks it starts alike, so the test fails
and the trace points at the cause. An error suppressed by `@` is left alone, and a handler that the test sets itself
sees the errors first.

Every suite, with the plugin in `testo.php`:

```php
use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\SuiteConfig;
use Thesis\TestoPlugin\PhpErrorsPlugin;

return new ApplicationConfig(
    suites: [
        new SuiteConfig(name: 'unit', location: [__DIR__ . '/tests']),
    ],
    plugins: [new PhpErrorsPlugin()],
);
```
