<!-- #region title -->
# Thesis Cache
<!-- #endregion title -->

<!-- #region description -->
A cache contract for async PHP with on-demand loading and atomic take().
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
use Thesis\Cache;
use Time\Duration;

/** @var Cache<User|null> $users */
$user = $users->getOrCompute(
    key: $email,
    compute: $repository->findByEmail(...),
    ttl: Duration::fromMinutes(5),
);
```

## Installation

```shell
composer require thesis/cache
```

Use `Thesis\Cache` as a parameter type and pass a store from your application.
Both stores include this package and protect against cache stampedes.

- [thesis/cache-local](https://thesis-php.dev/cache-local/) keeps PHP values in one process.
- [thesis/cache-shared-memory](https://thesis-php.dev/cache-shared-memory/) shares strings across processes on one host.

## Caching values

Keys can be any string. A call to `set()` replaces the value and its expiry. Omit the TTL for no expiry.
A zero or negative TTL deletes the key. Use `get()` to read a value without changing its expiry.
Use `delete()` to invalidate it or `take()` to read and remove it in one atomic operation.

```php
$missing = new \stdClass();
$user = $users->get($email, default: $missing);

if ($user === $missing) {
    $user = $repository->findByEmail($email);
    $users->set($email, $user, ttl: Duration::fromMinutes(5));
}
```

Both `get()` and `take()` return the default for a missing or expired key. A stored `null` is a hit.
Pass a distinct object as the default to distinguish it from a miss.

## Taking a value

Use `take()` when only one caller should receive a stored value. Two concurrent calls to `take()` cannot
both return the same entry. With separate calls to `get()` and `delete()`, both callers could read it first.

```php
$messages->set('notice:42', 'Saved');
$messages->take('notice:42'); // 'Saved'
$messages->take('notice:42', default: ''); // ''
```

## Loading values

On a miss, `getOrCompute()` passes the key to your callback, stores the result and returns it.
Each store defines which callers share a load and how writes interact with a pending load.

To cache a missing user for one minute and a known user for an hour, choose the TTL from the computed value.

```php
$user = $users->getOrCompute(
    key: $email,
    compute: $repository->findByEmail(...),
    ttl: static fn(?User $user) => Duration::fromMinutes(
        $user === null ? 1 : 60,
    ),
);
```

The TTL callback runs once after a successful computation. A hit skips both callbacks.
Return `null` for no expiry or `Duration::fromSeconds(0)` to return the computed value without caching it.

## Sharing a store

Wrap the same store in two instances of `Cache\Prefixed` to keep user and order keys separate.

```php
use Thesis\Cache;

$users = new Cache\Prefixed($store, prefix: 'users:');
$orders = new Cache\Prefixed($store, prefix: 'orders:');

$users->set('42', $user);   // users:42
$orders->set('42', $order); // orders:42
```

Include the separator in each prefix. `$users->getOrCompute('42', $compute)` uses `users:42` in the store
and passes `'42'` to your callback.

## Storing PHP values in a string cache

Wrap a trusted `Cache<string>` in `Cache\PhpSerialized` to store values using PHP serialization.
Use it only when you trust everyone who can write these keys. PHP can load classes and run object
hooks during `unserialize()`. Those hooks and autoloaders must run synchronously.

```php
use Thesis\Cache;

/** @var Cache\PhpSerialized<\DateTimeImmutable> $dates */
$dates = new Cache\PhpSerialized($store);
$dates->set('last-sync', new \DateTimeImmutable());
$lastSync = $dates->get('last-sync');
```

Use values that survive a PHP serialization round trip. On a miss, `getOrCompute()` passes the original
value to the TTL callback and returns that value. A hit restores the stored value, including `false`
and `null`. The store still coordinates concurrent loads.

A warning from `unserialize()` raises `UnexpectedValueException`. If restoring a value fails during
`take()`, the store has already removed the entry.

### Using another format

Extend `Cache\Serialized<V>` and implement two protected methods. `serialize()` converts a value to
a string and `deserialize()` restores it. All callers sharing a key must use the same format.

```php
/** @extends Cache\Serialized<\DateTimeImmutable> */
final readonly class Dates extends Cache\Serialized
{
    protected function serialize(mixed $value): string
    {
        return $value->format('Y-m-d\TH:i:s.uP');
    }

    protected function deserialize(string $bytes): \DateTimeImmutable
    {
        return new \DateTimeImmutable($bytes);
    }
}

$dates = new Dates($store);
```

## Disabling caching

Pass a `Thesis\Cache\None` to disable caching. It discards writes and returns the default on every read.
Each `getOrCompute()` runs the computation and any TTL callback independently, so errors still propagate.
