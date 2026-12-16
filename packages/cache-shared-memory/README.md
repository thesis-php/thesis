<!-- #region title -->
# Thesis Shared Memory Cache
<!-- #endregion title -->

<!-- #region description -->
A shared memory cache that coordinates concurrent loads across PHP processes on one host.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/cache-shared-memory/php)](https://packagist.org/packages/thesis/cache-shared-memory)
[![Release](https://img.shields.io/github/v/release/thesis-php/cache-shared-memory)](https://github.com/thesis-php/cache-shared-memory/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/cache-shared-memory/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=cache-shared-memory)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/cache-shared-memory/src)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/cache-shared-memory/)

> This read-only repository mirrors
> [`packages/cache-shared-memory`](https://github.com/thesis-php/thesis/tree/main/packages/cache-shared-memory).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```php
use Thesis\Cache\SharedMemory;

$cache = SharedMemory::create(key: 12345, size: 64 * 1024 * 1024);
$cache->set('locale:42', 'fr');
```

## Installation

```shell
composer require thesis/cache-shared-memory
```

## Sharing a cache

Create the cache once before starting the workers. Each worker can then open it independently.

```php
use function Thesis\Time\minutes;

$cache = SharedMemory::open(key: 12345);

$locale = $cache->getOrCompute(
    key: 'locale:42',
    compute: static fn() => $users->locale(42),
    ttl: minutes(5),
);
```

Use the same Unix user, System V IPC namespace and monotonic clock in every process.
Choose a system key between 1 and 134217727. Reserve that shared memory key and the 16 semaphore keys
from `key * 16` through `key * 16 + 15` exclusively for this cache. Other applications must leave them free.
A cache key such as `'locale:42'` can be any binary string.

The segment survives process exit. After all workers stop, call `$cache->destroy()` once to remove the
semaphores and mark the segment for deletion. It tries every removal and reports the first error.
Release all handles to free the memory.
A replacement supervisor can open the existing cache and destroy it. Never race shutdown with startup.

## Space limits

The segment reserves 20 bytes for its header and uses the remaining space in groups of four slots.
Choose `slotSize` at creation. Each slot needs 33 bytes of metadata and enough space for the key and value together.
The default of 16,384 bytes leaves 16,351 bytes for both strings. Opening a cache reads its settings from the segment.

A key can occupy any of the four slots in its group. A write reuses a free or expired slot first, then replaces
the oldest stored value in that group. A busy group can evict an entry even with space elsewhere in the segment.
If all four slots hold pending loads, a new key can displace a load.

## Concurrent loads

A miss reserves a slot while the caller runs its computation and optional TTL callback. Other callers of
`getOrCompute()` on that key wait and retry. A hit skips both callbacks.
[TTL rules](https://thesis-php.dev/cache/#loading-values) use the system monotonic clock, including in tests.
The TTL starts when the value is stored.

[`take()`](https://thesis-php.dev/cache/#taking-a-value) reads and removes a stored value atomically across processes.
During a pending load, `get()` and `take()` return the default and leave the load in progress.

`set()` and `delete()` take effect without waiting for the callbacks. A late result still reaches its caller
but cannot overwrite the write or undo the deletion. This also applies to writes from inside a callback.

A reservation expires after 30 seconds by default so other processes can retry if its owner dies.
Set `lease` to a positive duration longer than both callbacks together. Expiry or eviction allows another
caller to start computing. The previous owner can no longer publish its result.

Waiting for a busy semaphore or a pending load suspends the caller with short, cancellable delays.
Cancellation while waiting skips the write. If a callback fails, its caller receives the exception and
the cache tries to release the reservation immediately. If cleanup fails, the lease still expires.
A callback or its child task that tries to wait for its own reservation gets a `LogicException`.

## Storage errors

Catch `Thesis\Cache\SharedMemoryException` for system errors, an occupied key on creation, a missing or
incompatible segment on open, or a key and value too large for one slot. An oversized `set()` preserves
the previous value. To store larger entries, create a cache with a larger `slotSize`.

## Interrupted startup

If the creator died during `create()`, stop all users of the cache and try `open()` first. If the header is
incomplete, the owner of the reserved keys can finish creation with the original arguments.

```php
$cache = SharedMemory::recover(key: 12345, size: 64 * 1024 * 1024);
```

`recover()` checks the size and the bytes already written to the header. It scans the entire segment for data
before writing anything. A missing segment, a complete cache, a conflicting header or any stored data causes
`SharedMemoryException`. Only use this after a known startup failure. A blank segment alone cannot prove ownership.
