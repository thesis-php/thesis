<!-- #region title -->
# Thesis Exceptionally
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/exceptionally/php)](https://packagist.org/packages/thesis/exceptionally)
[![Release](https://img.shields.io/github/v/release/thesis-php/exceptionally)](https://github.com/thesis-php/exceptionally/releases)
[![License](https://img.shields.io/packagist/l/thesis/exceptionally)](https://github.com/thesis-php/exceptionally/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://codecov.io/gh/thesis-php/thesis/branch/main/graph/badge.svg?component=exceptionally)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/exceptionally/src)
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

`exceptionally()` turns PHP errors into exceptions, for a synchronous callable. You can call it in any fiber.
It throws selected errors even under `@`. Use `Thesis\exceptionallyIfReported()` to respect `error_reporting()` and `@`.
The callable must stay in that fiber and restore any error handlers it installs before it returns or throws.

```php
use function Thesis\exceptionally;

// throws \ErrorException instead of a warning and false
$content = exceptionally(static fn() => file_get_contents('/path/to/file'));
```

## Installation

```shell
composer require thesis/exceptionally
```

Requires PHP 8.2+. No extensions.
