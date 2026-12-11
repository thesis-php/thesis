<!-- #region title -->
# Thesis Exceptionally
<!-- #endregion title -->

<!-- #region description -->
Turns PHP errors into exceptions.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/exceptionally/php)](https://packagist.org/packages/thesis/exceptionally)
[![Release](https://img.shields.io/github/v/release/thesis-php/exceptionally)](https://github.com/thesis-php/exceptionally/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/exceptionally/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=exceptionally)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/exceptionally/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dexceptionally)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=exceptionally)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/exceptionally/)

> This read-only repository mirrors
> [`packages/exceptionally`](https://github.com/thesis-php/thesis/tree/main/packages/exceptionally).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

`Thesis\exceptionally()` and `Thesis\exceptionallyIfReported()` run a callable and convert PHP errors into
[`\ErrorException`](https://www.php.net/ErrorException), preserving the original message, severity, file and line.

- `exceptionally()` throws for selected error levels even when
  [`@`](https://www.php.net/language.operators.errorcontrol) or
  [`error_reporting()`](https://www.php.net/error_reporting) suppresses the error.
- `exceptionallyIfReported()` throws for those levels only when PHP's reporting settings allow the error.

```php
use function Thesis\exceptionally;

try {
    $content = exceptionally(file_get_contents('/path/to/file', ...));
} catch (\ErrorException $error) {
    // handle
}
```

## Installation

```shell
composer require thesis/exceptionally
```

## Error levels

By default, both functions select all error levels except
[`E_DEPRECATED`](https://www.php.net/errorfunc.constants#constant.e-deprecated) and
[`E_USER_DEPRECATED`](https://www.php.net/errorfunc.constants#constant.e-user-deprecated).
Pass an error mask as the second argument to choose which levels to convert.

```php
exceptionally($fn, E_WARNING | E_USER_WARNING);
exceptionally($fn, E_ALL); // Include deprecations.
```

Both functions pass errors they leave unconverted to the previous handler. In nested calls, the innermost call
determines which levels to convert and whether to respect suppression.

## How it works

Both functions install a temporary PHP error handler with
[`set_error_handler()`](https://www.php.net/set_error_handler) before invoking the callable.
When the callable returns or throws, a `finally` block calls
[`restore_error_handler()`](https://www.php.net/restore_error_handler) to restore the
previous handler.
PHP removes one handler at a time, so if the callable installs its own handler, restore it in its own `finally` block.

## Caveats

**Returning `false`.** Both functions return the callable's result unless it is `false`. In that case they throw an
`\ErrorException` with severity
[`E_WARNING`](https://www.php.net/errorfunc.constants#constant.e-warning),
even if PHP emitted no warning. If `false` is expected,
convert it inside the callable. For example, map the end-of-file result from [`fgets()`](https://www.php.net/fgets)
to `null`.

**Generators.** Calling a generator function returns a generator before its body runs. To catch warnings during
iteration, wrap the operation that can warn inside the generator body.

**Fibers.** PHP shares error handlers across fibers. Do not suspend the current fiber or start or resume another
fiber inside the callable.
