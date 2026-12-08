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
[Documentation](https://thesis-php.github.io/thesis/source-location/)

> This read-only repository mirrors
> [`packages/source-location`](https://github.com/thesis-php/thesis/tree/main/packages/source-location).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Find the file and line of a call, function or class declaration.

## Installation

```shell
composer require thesis/source-location
```

## Call site

A `CallSite` tells you which function or method was called and where the call was made.

Suppose your application calls `send()` and the library calls `write()`:

```php
// /app/lib/client.php
use Thesis\SourceLocation\CallSite;

function send(): void
{
    write(); // line 7
}

function write(): void
{
    $here = CallSite::immediate();
    var_dump((string) $here?->location); // "/app/lib/client.php:7"

    $app = CallSite::outside([__DIR__]);
    var_dump((string) $app?->location); // "/app/run.php:42"
}
```

```php
// /app/run.php, line 42
send();
```

- `CallSite::immediate()` finds the call to `write()`. It returns `null` if the call has no source line.
- `CallSite::outside([__DIR__])` skips calls written in the library and finds the call to `send()`.
  It returns `null` if no call matches within `$limit` frames (default 20).
- `CallSite::fromFrame($frame)` reads one frame from an existing stack trace. It returns `null` if the frame
  lacks a file, a positive line number or a function name.
- `new CallSite($location, 'send', null)` builds the same value from known fields.
  The last argument is the class name for a method, or `null` for a function.

## Code location

A `Location` identifies a line in a source file by its path and line number.

Look up the `send()` function from the example above:

```php
use Thesis\SourceLocation\Location;

$location = Location::ofFunction(new \ReflectionFunction('send'));
var_dump((string) $location); // "/app/lib/client.php:5"
var_dump($location?->short);  // "lib/client.php:5" (project in /app)
```

- `Location::ofFunction($function)` takes a reflected function, closure or method. It returns `null` for built-ins.
- `Location::ofClass($class)` takes a reflected class. It returns `null` for built-in classes.
- `Location::of($file, $line)` creates a location from a known path and line number.
- `$location->file` and `$location->line` give the path and line separately. `(string) $location` joins them as `file:line`.
- `$location->shortFile` gives the path relative to the Composer project root. `$location->short` adds the line number.
  Both keep the original path when the file is outside the project or the root is unknown.

For calls and declarations inside [`eval()`](https://www.php.net/eval), the location points to the line that ran
`eval()`. Nested evaluations point to the outermost one:

```php
// /app/run.php, line 42
$fn = eval('return eval("return static fn() => 42;");');
$location = Location::ofFunction(new \ReflectionFunction($fn));
var_dump((string) $location); // "/app/run.php:42"
```
