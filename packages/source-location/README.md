<!-- #region title -->
# Thesis Source Location
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/source-location/php)](https://packagist.org/packages/thesis/source-location)
[![Release](https://img.shields.io/github/v/release/thesis-php/source-location)](https://github.com/thesis-php/source-location/releases)
[![License](https://img.shields.io/packagist/l/thesis/source-location)](https://github.com/thesis-php/source-location/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://codecov.io/gh/thesis-php/thesis/branch/main/graph/badge.svg?component=source-location)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/source-location/src)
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

Find source lines and call sites outside library code, including locations in `eval()` code.

```php
use function Thesis\SourceLocation\caller;

final class Container
{
    public function register(string $id): void
    {
        // The line of the application that called register(), not of the library.
        $this->declaredAt[$id] = caller(skip: [__DIR__])?->location;
    }
}
```

## Installation

```shell
composer require thesis/source-location
```

Requires PHP 8.4+. No extensions.

## Location

`Location` is a file and a line. `Location::of()` resolves the code of `eval()` to the line of the outermost `eval()`,
`Location::ofFunction()` is where a function is declared (`null` for an internal one).

```php
$location = Location::of("/app/src/foo.php(7) : eval()'d code", 3);
(string) $location;   // /app/src/foo.php:7
$location->shortFile; // src/foo.php: the path from the root of the Composer project, if the file is under it

Location::ofFunction(new \ReflectionFunction(static fn() => null)); // the file and the line of the closure
```

`(string) $location` has the full path: it is exact, and a terminal or an IDE opens it. `shortFile` is for reading.

## Caller

`caller(array $skip, int $limit = 20): ?Caller` finds the first call of the stack, from the innermost, written in a file
outside the directories of `$skip`: the call of a library from the code that uses it. It gives where the call is written
and what it calls:

```php
$caller = caller(skip: [__DIR__]);
$caller->location; // /app/src/Handler.php:42
$caller->callee;   // App\Library\Container::register
(string) $caller;  // App\Library\Container::register() at /app/src/Handler.php:42
```

A closure is named as PHP names it (`{closure:App\Client::send():12}`), an anonymous class without where
it is declared (`class@anonymous::send`, `{closure:class@anonymous::send():12}`): the full name of the class
has a NUL byte, which ends the string in a log.

It returns `null` if no call within `$limit` frames is outside `$skip`: a call made by the engine itself
(a callback of the event loop) is written nowhere and is passed over. Skip the directory of the event loop too
when the library runs its own code in its callbacks.
