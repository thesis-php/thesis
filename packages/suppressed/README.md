<!-- #region title -->
# Thesis Suppressed
<!-- #endregion title -->

<!-- #region description -->
Keeps the original exception and any errors raised during cleanup.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/suppressed/php)](https://packagist.org/packages/thesis/suppressed)
[![Release](https://img.shields.io/github/v/release/thesis-php/suppressed)](https://github.com/thesis-php/suppressed/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/suppressed/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=suppressed)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/suppressed/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dsuppressed)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=suppressed)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/suppressed/)

> This read-only repository mirrors
> [`packages/suppressed`](https://github.com/thesis-php/thesis/tree/main/packages/suppressed).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

After catching a transaction error, you can report a failed rollback and still rethrow the original `$error`.

```php
use Thesis\Suppressed;

try {
    $transaction->rollback();
} catch (\Throwable $rollbackError) {
    Suppressed::add($error, $rollbackError);
}

foreach (Suppressed::all($error) as $failure) {
    echo $failure->getMessage(), PHP_EOL;
}

throw $error;
```

## Installation

```shell
composer require thesis/suppressed
```

## Attaching failures

Use `Suppressed::add($error, $failure)` when you already have the primary exception.
Both arguments accept any [`Throwable`](https://www.php.net/Throwable). The original exception keeps its cause.
Adding the same object again or attaching an exception to itself has no effect.

## Combining failures

Use `Suppressed::combine($primary, $next)` when you want to keep the first failure and continue working.
For example, try to close every resource even if one fails.

```php
$failure = null;

foreach ($resources as $resource) {
    try {
        $resource->close();
    } catch (\Throwable $error) {
        $failure = Suppressed::combine($failure, $error);
    }
}

if ($failure !== null) {
    throw $failure;
}
```

When `$primary` is null, `combine()` returns `$next`. Otherwise it attaches `$next` with `add()` and returns
`$primary`. The caller can read the later failures with `Suppressed::all()`.

## Reading failures

`Suppressed::all($error)` returns the failures attached directly to `$error` in the order you added them.
It returns an empty list when there are none. Each failure can have its own suppressed exceptions.
If you follow the links recursively, track the objects you have visited to avoid cycles.

## Logging failures

[Thesis Logger](https://thesis-php.dev/logger/#suppressed-exceptions) includes suppressed failures
when you log the original exception.

## Exception lifetime

`Suppressed` stores failures in a [`WeakMap`](https://www.php.net/WeakMap). The map holds a weak reference to the
original exception. As long as you keep that exception, its attached failures stay available, even if you rethrow it.
When PHP frees the original exception, the map releases its references to the attached failures.
Even in a long-running worker, you never need to clear the map between jobs.
