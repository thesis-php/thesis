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
composer require thesis/cache
```

## Caching values

`Cache` defines `get()`, `getOrCompute()`, `set()` and `delete()` for any store.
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

On a hit, `getOrCompute()` returns the cached value, including `null`, and keeps the original expiry.
On a miss, it passes the key to your callback, stores the result with the supplied TTL and returns it.
Each implementation defines which callers share a load and how writes interact with a pending load.

Share one `LocalCache` instance between tasks in a process.
You cannot clone a `LocalCache`. Create a new instance for an independent cache.
While one task loads a missing key, other tasks that miss on that key wait and then check the cache again.
Hits return immediately. Different keys can load concurrently.

```php
use Thesis\Cache\LocalCache;
use function Thesis\Time\minutes;

$users = new LocalCache(capacity: 1000);
$user = $users->getOrCompute(
    key: $email,
    compute: $repository->findByEmail(...),
    ttl: minutes(5),
);
```

To choose the TTL from the computed value, pass a callback as `ttl`. For example, cache a missing user
for one minute and a known user for an hour.

```php
use function Thesis\Time\hours;

$user = $users->getOrCompute(
    key: $email,
    compute: $repository->findByEmail(...),
    ttl: static fn(?User $user) => $user === null ? minutes(1) : hours(1),
);
```

The TTL callback runs once after a successful computation. A hit skips both callbacks.
Return `null` for no expiry or `Thesis\Time\ZERO_DURATION` to return the computed value without caching it.

`LocalCache` runs both callbacks in the caller's fiber. If either throws, including on cancellation,
a waiter can retry a missing key. With a zero or negative TTL, callers run their callbacks in turn.
Waiting writers get their turn before later misses.

The cache checks cancellation only when waiting for its turn. Once the value and TTL are ready, the cache
tries to store the value even if the task was cancelled. For example, a callback protected by `shield()` can fill
the cache after its caller's deadline.

## Invalidating entries

After changing the source data, call `delete()` on the same `LocalCache` used for reads.
If another task is still loading the old value, deletion waits for it to finish and then removes it.
`set()` also waits for the load.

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

## Sharing a store

Wrap a store in `PrefixCache` to give users and orders separate keys while sharing one capacity limit.

```php
use Thesis\Cache\LocalCache;
use Thesis\Cache\PrefixCache;

$store = new LocalCache(capacity: 1000);
$users = new PrefixCache($store, prefix: 'users:');
$orders = new PrefixCache($store, prefix: 'orders:');

$users->set('42', $user);   // users:42
$orders->set('42', $order); // orders:42
```

Include the separator in each prefix. When you call `$users->getOrCompute('42', $compute)`, the shared cache
coordinates loads and writes for `users:42`. On a miss, `$compute` receives `'42'`.

## Disabling the cache

Type consumers against `Cache` and pass a `NullCache` to disable caching. It discards writes and returns the
caller's default on every read. Each `getOrCompute()` computes the value independently and runs the TTL
callback if supplied, so disabling the cache preserves errors from either callback.
