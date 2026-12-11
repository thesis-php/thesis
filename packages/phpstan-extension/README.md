<!-- #region title -->
# Thesis PHPStan Extension
<!-- #endregion title -->

<!-- #region description -->
PHPStan support for Thesis.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/phpstan-extension/php)](https://packagist.org/packages/thesis/phpstan-extension)
[![Release](https://img.shields.io/github/v/release/thesis-php/phpstan-extension)](https://github.com/thesis-php/phpstan-extension/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/phpstan-extension/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/phpstan-extension/)

> This read-only repository mirrors
> [`packages/phpstan-extension`](https://github.com/thesis-php/thesis/tree/main/packages/phpstan-extension).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

## Installation

```shell
composer require --dev thesis/phpstan-extension
```

[phpstan/extension-installer](https://github.com/phpstan/extension-installer) loads the extension automatically.
If you configure PHPStan manually, add this to your `phpstan.neon`:

```neon
includes:
    - vendor/thesis/phpstan-extension/extension.neon
```

The extension applies these types only to packages installed in your project. Installing it does not install
[`thesis/async`](https://thesis-php.github.io/thesis/async/) or
[`thesis/time`](https://thesis-php.github.io/thesis/time/).

## `all()`

If a callback returns `T`, PHPStan infers `T` at the same key in the result.
Lists stay lists, and non-empty arrays stay non-empty.

```php
use function Thesis\Async\all;

\PHPStan\dumpType(all([
    'article' => $articles->get($id, ...),
    'comments' => $comments->forArticle($id, ...),
]));
// array{article: Article, comments: list<Comment>}
```

## `allSettled()`

If a callback returns `T`, PHPStan infers `Settled<T>` at the same key in the result.
Lists stay lists, and non-empty arrays stay non-empty.

```php
use function Thesis\Async\allSettled;

\PHPStan\dumpType(allSettled([
    'article' => $articles->get($id, ...),
    'comments' => $comments->forArticle($id, ...),
]));
// array{
//     article: Thesis\Async\Settled<Article>,
//     comments: Thesis\Async\Settled<list<Comment>>
// }
```

## `map()`

For an array, PHPStan keeps the input keys and gives each value the callback's return type.
List and non-empty array types carry over. For a generator, PHPStan uses the return type from the package's PHPDoc.

```php
use function Thesis\Async\map;

\PHPStan\dumpType(map(
    items: [
        'morning' => $leadId,
        'evening' => $followUpId,
    ],
    concurrency: 2,
    fn: $articles->get(...),
));
// array{morning: Article, evening: Article}
```

## `ZERO_DURATION`

[`ZERO_DURATION`](https://thesis-php.dev/time/#creating-durations) is created at runtime by passing
`Duration::fromSeconds(0)` to [`define()`](https://www.php.net/define). PHPStan infers `mixed` for this declaration.
The extension supplies its type:

```php
use const Thesis\Time\ZERO_DURATION;

\PHPStan\dumpType(ZERO_DURATION); // Time\Duration
```
