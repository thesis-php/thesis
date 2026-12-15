<!-- #region title -->
# Thesis Cache Local
<!-- #endregion title -->

<!-- #region description -->
An in-memory LRU cache that protects against cache stampedes within a process.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/cache-local/php)](https://packagist.org/packages/thesis/cache-local)
[![Release](https://img.shields.io/github/v/release/thesis-php/cache-local)](https://github.com/thesis-php/cache-local/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/cache-local/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=cache-local)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/cache-local/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dcache-local)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=cache-local)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/cache-local/)

> This read-only repository mirrors
> [`packages/cache-local`](https://github.com/thesis-php/thesis/tree/main/packages/cache-local).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```php
use Thesis\Cache\LocalCache;
use function Thesis\Time\minutes;

/** @var LocalCache<User> $users */
$users = new LocalCache(capacity: 10_000);

// Concurrent requests for the same user share the cached result.
$user = $users->getOrCompute(
    key: $email,
    compute: $repository->findByEmail(...),
    ttl: minutes(5),
);
```

## Installation

```shell
composer require thesis/cache-local
```

## Caching values

`LocalCache` implements [`Thesis\Cache`](https://thesis-php.dev/cache/) in memory. Choose a capacity in entries.
When the cache is full, it evicts the least recently used entry to make room. Omit the capacity for an unlimited cache.

```php
use Thesis\Cache\LocalCache;
use function Thesis\Time\minutes;

$cache = new LocalCache(capacity: 1000);
$cache->set('locale:42', 'fr', ttl: minutes(5));

$cache->get('locale:42', default: 'en'); // 'fr'
$cache->take('locale:42'); // 'fr'
$cache->get('locale:42', default: 'en'); // 'en'
```

A write replaces both the value and its expiry. Omit the TTL to keep the value until replacement, deletion or eviction.
A zero or negative TTL deletes the entry. A hit on `get()` or `getOrCompute()` marks the entry as recently used
and keeps its original expiry. [`take()`](https://thesis-php.dev/cache/#taking-a-value) reads and removes it atomically.

`LocalCache` accepts any string as a key and keeps objects by reference. Expiry follows the async clock, including
virtual time in tests. Expired entries are removed on access and swept on writes or when you call `count($cache)`.
The count includes only live entries. A deadline beyond the clock's range leaves the entry without an expiry.

## Concurrent loads

Share one `LocalCache` instance between tasks in a process.
You cannot clone a `LocalCache`. Create a new instance for an independent cache.
While one task loads a missing key, other tasks that miss on that key wait and then check the cache again.
Hits return immediately. Different keys can load concurrently.

`LocalCache` runs the computation and any [TTL callback](https://thesis-php.dev/cache/#loading-values)
in the caller's fiber. If either throws, including on cancellation,
a waiter can retry a missing key. With a zero or negative TTL, callers run their callbacks in turn.
Waiting writers get their turn before later misses.

The cache checks cancellation only when waiting for its turn. Once the value and TTL are ready, the cache
tries to store the value even if the task was cancelled. For example, a callback protected by `shield()` can fill
the cache after its caller's deadline.

## Invalidating entries

After changing the source data, call `delete()` on the same `LocalCache` used for reads.
If another task is still loading the old value, deletion waits for it to finish and then removes it.
`set()` and `take()` also wait for the load. If two tasks wait to take the same entry, the first gets the
stored value and the second gets its default unless another write intervenes.

Cancellation while waiting for the key skips the write.
Use `shield()` when a successful save must invalidate the cached value
even if the request is cancelled.

```php
use function Thesis\Async\shield;

$repository->save($user);
shield(static fn() => $users->delete($email));
```

The callback can write or load the same key again in its own fiber. Its final result replaces any nested write.
Waiting for a child task that needs to write the same key will deadlock. When callbacks need several keys,
access them in a consistent order.
