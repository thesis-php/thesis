# thesis/cache

This package defines the cache interface, provides an in-process cache and protects against cache stampedes.

## Invariants that must not be broken

- A TTL is `?Time\Duration`: null keeps the entry, zero or negative deletes it (as in PSR-16).
  `getOrCompute()` also accepts a TTL callback. Run it once on the computed value before storing it, under
  the same lock as the computation in `LocalCache`. A hit skips both callbacks. Even `NullCache` runs the
  TTL callback so disabling caching cannot hide a failure.
- Use the default of `get()` to distinguish a miss from a stored null. A cached null is a hit.
- Nothing in the package runs in the background: no timers, no spawned tasks, so a cache needs no `Group`
  and no `start()` (`services.md`).
- `LocalCache` keeps the order of use in a list through the entries (`Entry::$newer`, `Entry::$olderKey`),
  the array is only an index: `array_key_first()` of an array in LRU order scans the holes that unset() leaves
  at its start, O(n) per eviction until PHP compacts the table. The link back is a key, not the entry,
  so the list has no cycles. Every operation is O(1), O(log n) for an entry with a TTL.
- An entry that leaves `LocalCache` (deleted, replaced, evicted, expired and read) is freed at once, its value too:
  the expiry heap holds entries weakly (`Internal\Expiry`). An expired entry that is not read is dropped by the next
  `set()`, which first drops all entries that have expired, before it evicts over the capacity. Dead nodes are
  skipped at the top, and the heap is rebuilt from its live nodes once it holds more than twice as many as there are
  entries with a TTL. A test checks a `\WeakReference` for each way out.
  `count()` drops the expired entries the same way, so it never counts an entry that `get()` would miss.
- The destructor of a value may suspend the fiber. `set()` and `count()` keep the entries that leave the cache
  in local variables until the cache is consistent again, so the destructors run only when the method returns.
  Keep every expired entry until then. A destructor that reads the key being set must see the new value.
  After freeing an expired entry in `get()`, check the key again. If another fiber stored a fresh value during
  the destructor, reporting a miss would let `getOrCompute()` overwrite it.
- Expiry times use 64-bit integer nanoseconds. A TTL that would overflow the deadline is no expiry, and nothing changes before it is computed:
  `set()` never throws for a TTL and never loses the old value on a failure.
- A numeric string key becomes an int as an array key: `LocalCache` takes keys from `Entry::$key`, never from
  the array, and the contract tests `'1'`, `'01'` and `'-1'`.
- Time is taken from `Thesis\Async\now()`, never from `hrtime()` or a wall clock: virtual time must move it.
- `LocalCache` computes in the caller's fiber. A cancellation reaches only that caller
  and the computation it started. The fiber may reenter its key. Waiting for a child that needs to write the
  same key deadlocks. `tests/LocalCacheLoadingTest.php` checks these guarantees.
- `get()` and a hit of `getOrCompute()` never wait for a load. `set()` and `delete()` wait for a load by another
  fiber on the same key. Otherwise the load could restore a stale value after invalidation for a whole TTL.
  Cancellation while waiting skips the write. Rejected: shielding writes inside the cache would make an
  unbounded wait uncancellable. The caller can use `shield()`.
- `LocalCache` uses one `KeyedMutex`. On every miss, reread the entry inside `synchronizedKey()` before
  computing. Another caller may have filled the key while this one waited.
  Only `set()` and `delete()` use `isLocked()` to skip the lock on a free key. A key reserved for a waiter
  still counts as locked. Nothing may suspend between the check and completing a direct update.
  Destructors may suspend once the cache is consistent.
  Rejected: waking all waiters with a `Deferred`.
  Repeated misses with a zero TTL could overtake a queued writer forever and wake every waiter on each miss.
- Keep `LocalCache` uncloneable. A shallow copy shares the LRU links, expiry heap and mutex.

## Decisions

- Our own interface, not PSR-6/PSR-16: their TTL is `null|int|DateInterval`, values are `mixed` without generics,
  keys are restricted to the characters of other backends, and PSR-6 adds items and deferred saves for nothing.
  PSR-16 may come as a bridge (`cache-psr16`) for libraries that take it; the other direction is useless,
  a synchronous PSR cache blocks the event loop.
- `get($key, $default)` with a template type of the default, not `?Entry` or an exception on a miss:
  one call, exact types, and a stored null is told from a miss by a sentinel default.
  Rejected: a default in the constructor of the cache. The default belongs to the call site, and one cache
  is shared by callers that need different ones.
- No `has()`: it races with other fibers, `get()` with a default answers the same question atomically.
- Keep `getOrCompute()` on `Cache` so callers can add a prefix or disable caching without changing interfaces.
  Each store documents which callers share a load and how writes interact with a pending load.
- Let `KeyedMutex` manage the queue for each key. In 12 runs on PHP 8.6 aarch64, replacing a `Load` and
  `Mutex` per busy key cut the median cost of an uncontended miss without a TTL from 2.64 to 2.27 µs.
  With `PermitPool::$isLocked`, skipping the lock on a free key cut `set()` without a TTL from 2.16 to
  0.93 µs and `delete()` from 1.48 to 0.30 µs in 12 paired runs.
  Rejected: checking `isLocked()` to skip the second read on
  an uncontended miss. The extra branch changed the median cost by less than 1%.
- Rejected: a generic loading decorator. `LocalCache` already coordinates its callers, and a local mutex
  cannot coordinate processes that share a remote store.
  Rejected: a function `getOrCompute($cache, ...)` with a mutex per cache in a `WeakMap`. A direct
  `$cache->delete()` would bypass the lock, and a second function for it would be forgotten.
- From amphp's `AtomicCache` we take the locked writes and the read again under the lock. Rejected:
  `null` as a miss, wrapping every failure
  in `CacheException` (the caller loses the type of the failure of its own `$compute`), a non-reentrant lock
  (a nested call of the same key deadlocks), `compute()` and `computeIfPresent()` until someone needs them.
- Rejected: sharing the first caller's result or exception directly with waiters. Its cancellation would fail
  every waiter. Running the computation in its own task would require an owner of background work.
- `tests/CacheContract.php` is the test every implementation extends: `createCache()`, `ttl()` for a store
  that expires on ticks (at least `sec(2)` then), `wait()` for a store on another clock under virtual time.
  Only what every cache must do, with string values, so a `Cache<string>` of a remote store passes as is.
  What one implementation adds (null, objects as they are, an exact TTL, eviction) stays in its test.
  It is in `tests/`, so only packages of the monorepo reach it (by `requireDev`): the archive has no `tests/`.
  Shipping it to third parties (`dist` or a package of its own) waits for one who needs it.
- A miss inside the package is `Internal\Missing::Value`, an enum case: no user value is identical to it,
  and PHPStan narrows `V|Missing` by `!==`.
- Rejected: a sweep of all entries for expiry (on a timer, or once per as many writes as there are entries):
  a full cache of live entries would pay O(n) on a `set()` that has to evict. The heap costs O(log n) per entry
  with a TTL. Rejected: heap nodes that hold the entry strongly, they kept every replaced value until its TTL.
- `PrefixCache` prepends the prefix as is: no separator of its own (the store may have a convention) and no check
  that prefixes of one store do not collide. The prefix is a `public readonly` property, not a getter
  (`getKeyPrefix()` of amphp).
- `PrefixCache` delegates loading with the prefixed key so the store coordinates it with writes to the same key.
  The callback receives the original key so a repository lookup never sees the storage prefix.
- `NullCache` calls the callback on every lookup without coordination. Its tests do not extend `CacheContract`
  because the contract tests read back stored values.
- Taken from amphp later, when a store needs it: a decorator with a codec over `Cache<string>`
  (`SerializedCache`), `compute()` (an atomic read-modify-write), a marker interface for failures of a store.
  Rejected: `StringCache` and its adapter (it is `Cache<string>`), `delete(): ?bool`, iteration of `LocalCache`
  (it exposes the internals; `Countable` is taken, for tests and metrics), `ForbidCloning`/`ForbidSerialization`.
