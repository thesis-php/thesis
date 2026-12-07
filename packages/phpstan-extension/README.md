<!-- #region title -->
# Thesis PHPStan Extension
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/phpstan-extension/php)](https://packagist.org/packages/thesis/phpstan-extension)
[![Release](https://img.shields.io/github/v/release/thesis-php/phpstan-extension)](https://github.com/thesis-php/phpstan-extension/releases)
[![License](https://img.shields.io/packagist/l/thesis/phpstan-extension)](https://github.com/thesis-php/phpstan-extension/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/phpstan-extension`](https://github.com/thesis-php/thesis/tree/main/packages/phpstan-extension).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

This [PHPStan](https://phpstan.org) extension supplies types that PHPDoc generics cannot express.
The same extension works with any combination of Thesis packages.

## Installation

```shell
composer require --dev thesis/phpstan-extension
```

With [phpstan/extension-installer](https://github.com/phpstan/extension-installer) that is all.
Otherwise include the config:

```neon
includes:
    - vendor/thesis/phpstan-extension/extension.neon
```

Requires PHPStan 2.3+.

## thesis/async

`all()` and `allSettled()` of an array shape of callables return the shape of their results, a type per key:

```php
use function PHPStan\Testing\assertType;
use function Thesis\Async\all;
use function Thesis\Async\allSettled;

$report = all([
    'sales' => loadSales(...),
    'costs' => loadCosts(...),
]);
assertType('array{sales: Sales, costs: Costs}', $report);
// without the extension: array<'sales'|'costs', Sales|Costs>

[$results, $errors] = allSettled(['sales' => loadSales(...), 'costs' => loadCosts(...)]);
assertType('array{sales?: Sales, costs?: Costs}', $results);
assertType('array{sales?: Throwable, costs?: Throwable}', $errors);
```

`all()` and `map()` keep what is known of the keys of their input: a shape gives a shape, a list gives a list,
a non-empty array a non-empty one.

```php
use function Thesis\Async\map;

/** @var non-empty-list<string> $urls */
assertType('non-empty-list<Response>', map($urls, 10, fetch(...)));
// without the extension: array<int<0, max>, Response>

assertType('array{sales: Report, costs: Report}', map(['sales' => $sales, 'costs' => $costs], 2, report(...)));
// without the extension: array<'sales'|'costs', Report>
```

Without such a key or for a generator, the type of the PHPDoc stays. `race()`, `timeout()`, `async()` and the others
need no extension: their generics are precise.

## thesis/time

PHPStan infers `Time\Duration` for `Thesis\Time\ZERO_DURATION`, including when imported with `use const`.
