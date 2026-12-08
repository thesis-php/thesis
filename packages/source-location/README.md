<!-- #region title -->
# Thesis Source Location
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/source-location/php)](https://packagist.org/packages/thesis/source-location)
[![Release](https://img.shields.io/github/v/release/thesis-php/source-location)](https://github.com/thesis-php/source-location/releases)
[![License](https://img.shields.io/packagist/l/thesis/source-location)](https://github.com/thesis-php/source-location/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=source-location)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/source-location/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dsource-location)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=source-location)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/source-location`](https://github.com/thesis-php/thesis/tree/main/packages/source-location).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Find the file and line of a call or function declaration.

Use `caller()` inside a library to find the application line that called it. For example, an assertion helper in
`/app/lib/assertions.php` can report where a check failed:

```php
use function Thesis\SourceLocation\caller;

function check(bool $condition): void
{
    if ($condition) {
        return;
    }

    $call = caller(skip: [__DIR__]);
    $message = $call === null
        ? 'Check failed'
        : "Check failed at {$call->location}";

    throw new \RuntimeException($message);
}

// /app/src/Handler.php, line 42
check(false); // Check failed at /app/src/Handler.php:42
```

## Installation

```shell
composer require thesis/source-location
```

## Call sites

Pass `caller()` the directories that contain your library code. It walks the stack from the innermost frame and returns
the first call written outside those directories. If your library uses an event loop to invoke callbacks, include the
loop's directory to skip calls written there too.

On the returned `Caller`, `$location` identifies the file and line of the call, and `$callee` names the function or
method called. In the example above, casting the caller to a string gives `check() at /app/src/Handler.php:42`.
Closures keep their PHP names. Anonymous class names omit PHP's internal file and line suffix, so a method can appear
as `class@anonymous::send`.

## Source locations

Use `Location::of()` when you have a file and line. Use `Location::ofFunction()` with a reflected function, method or
closure to find the line where it was declared.

```php
use Thesis\SourceLocation\Location;

$location = Location::of('/app/src/Handler.php', 42);

// Composer project root: /app
echo $location;            // /app/src/Handler.php:42
echo $location->shortFile; // src/Handler.php
```

Read `$location->file` and `$location->line` separately when you need structured output. For files outside the project,
or if the project root is unavailable, `shortFile` keeps the original path. For code run by
[`eval()`](https://www.php.net/eval), both factories and `caller()` report the file and line of the outermost
evaluation.

## Missing locations

`caller()` skips frames without a source line, such as a callback invoked by the PHP engine. By default it examines
20 frames, including the call to `caller()` itself. If it finds no matching call, it returns `null`. Increase
`$limit` to search a deeper stack.

`Location::ofFunction()` returns `null` when reflection provides no source location, as with a built-in function.
