<!-- #region title -->
# Thesis Cache
<!-- #endregion title -->

<!-- #region description -->
Pluggable fiber-safe caching with stampede protection.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/cache/php)](https://packagist.org/packages/thesis/cache)
[![Release](https://img.shields.io/github/v/release/thesis-php/cache)](https://github.com/thesis-php/cache/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/cache/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=cache)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/cache/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dcache)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=cache)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/cache/)

> This read-only repository mirrors
> [`packages/cache`](https://github.com/thesis-php/thesis/tree/main/packages/cache).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```php
use Thesis\Cache\AtomicCache;
use Thesis\Cache\LocalCache;
use function Thesis\Time\minutes;

/** @var AtomicCache<User> $users */
$users = new AtomicCache(new LocalCache(capacity: 10_000));

// Concurrent requests for one user load it once: the others wait for the first.
$user = $users->getOrCompute(
    key: "user:{$id}",
    compute: $repository->find($id, ...),
    ttl: minutes(5),
);
```

## Installation

```shell
composer require thesis/cache
```

## Caching values

`Cache` defines three operations for any store: `get()`, `set()` and `delete()`.
`LocalCache` implements this interface in memory. Choose a capacity in entries.
When the cache is full, it evicts the least recently used entry to make room. Omit the capacity for an unlimited cache.

```php
use Thesis\Cache\LocalCache;
use function Thesis\Time\minutes;

$cache = new LocalCache(capacity: 1000);
$cache->set('locale:42', 'fr', ttl: minutes(5));

$cache->get('locale:42', default: 'en'); // 'fr'
$cache->delete('locale:42');
$cache->get('locale:42', default: 'en'); // 'en'
```

> [!TIP]
> `get()` returns its default only when the key is missing or expired. If you cache a lookup that can return `null`,
> pass a distinct object as the default to tell a cached `null` from a miss in a single read.
>
> ```php
> $missing = new \stdClass();
> $user = $cache->get($key, default: $missing);
>
> if ($user === $missing) {
>     $user = $repository->find($id);
>     $cache->set($key, $user, ttl: minutes(5));
> }
> ```

A write replaces both the value and its expiry. Omit the TTL to keep the value until replacement, deletion or eviction.
A zero or negative TTL deletes the entry. Reading an entry marks it as recently used and keeps its original expiry.

`LocalCache` accepts any string as a key and keeps objects by reference. Expiry follows the async clock, including
virtual time in tests. Expired entries are removed on access and swept on writes or when you call `count($cache)`.
The count includes only live entries. A deadline beyond the clock's range leaves the entry without an expiry.

## Loading on demand

When several tasks can request the same key, share an `AtomicCache` between them. On a miss, `getOrCompute()`
passes the key to your callback. One task loads the value while others requesting that key wait. Once stored, even
a `null` result is a hit. Hits bypass the lock, and different keys can load concurrently.

```php
use Thesis\Cache\AtomicCache;

$users = new AtomicCache(new LocalCache(capacity: 1000));
$user = $users->getOrCompute(
    key: $email,
    compute: $repository->findByEmail(...),
    ttl: minutes(5),
);
```

If the callback throws or its task is cancelled, the caller receives the error and the next waiter can try again.
With a zero or negative TTL, each waiter runs its own callback in turn. The default lock is local to the instance.
To coordinate across processes, supply both a shared store and a distributed `Thesis\Async\KeyedMutex`.

## Invalidating entries

After changing the source data, call `delete()` on the same `AtomicCache` used for reads. If an earlier lookup is
still loading the old value, deletion waits for it to finish and then removes it. Calling `set()` through the wrapper
also waits its turn. Writing directly to the underlying store bypasses this ordering.

If the task is cancelled while waiting for the lock, its write is skipped. Use `shield()` when a successful save
must invalidate the cached value even if the request is cancelled.

```php
use function Thesis\Async\shield;

$repository->save($user);
shield(static fn() => $users->delete($email));
```

The lock belongs to the fiber running the callback. That fiber can acquire it again. A child task that needs the same
lock will deadlock if the callback waits for it. When callbacks need several keys, acquire them in a consistent order.

## Sharing a store

Wrap a store in `PrefixCache` to give users and orders separate keys while sharing one capacity limit.

```php
use Thesis\Cache\PrefixCache;

$store = new LocalCache(capacity: 1000);
$users = new PrefixCache($store, prefix: 'users:');
$orders = new PrefixCache($store, prefix: 'orders:');

$users->set('42', $user);   // users:42
$orders->set('42', $order); // orders:42
```

Include the separator in each prefix. If both namespaces need `getOrCompute()`, wrap each `PrefixCache` in its own
`AtomicCache`. The lock sees the key before the prefix is added. Give each namespace its own mutex so a lookup
of user `42` can proceed independently of a lookup of order `42`.

## Disabling the cache

Type consumers against `Cache` and pass a `NullCache` to disable caching. It discards writes and returns the
caller's default on every read. An `AtomicCache` backed by `NullCache` runs the callback on every lookup.
