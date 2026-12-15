# thesis/cache-local

The in-process implementation of `Thesis\Cache` owns the async and 64-bit requirements.

## Invariants that must not be broken

- Run the TTL callback under the same lock as the computation. Start the TTL when both callbacks finish.
- Nothing in the package runs in the background: no timers, no spawned tasks, so a cache needs no `Group`
  and no `start()` (`services.md`).
- Only a bounded cache tracks the order of use. The list through `Entry::$newer` and `Entry::$olderKey` allows
  O(1) moves and evictions. The key on the way back avoids cycles. With an array in LRU order, `array_key_first()`
  scans the holes that `unset()` leaves at the start, O(n) per eviction until PHP compacts the table.
- The expiry queue holds weak references so it never retains a value after deletion, replacement, eviction,
  `take()` or a read after expiry. A test checks a `\WeakReference` for each way out. Use the negated deadline as the
  priority so SPL compares integers and the earliest deadline comes first. Check the entry against the index
  even when the weak reference is live. A local variable can still hold a removed entry.
- Track the number of entries with a TTL on insertion and removal. Moving an entry in the LRU list leaves
  this count unchanged. Skip dead nodes at the top. Rebuild when dead nodes outnumber live entries with a TTL.
  Check on removal, once per batch for expiry. Waiting for the next write kept dead nodes after mass deletion.
- Both `set()` and `count()` drop all expired entries. This keeps live entries from being evicted to make room
  and excludes expired entries from the count. Reads of entries without a TTL skip the clock.
- The destructor of a value may suspend the fiber. `set()` and `count()` keep the entries that leave the cache
  in local variables until the cache is consistent again, so the destructors run only when the method returns.
  Keep every expired entry until then. A destructor that reads the key being set must see the new value.
  After freeing an expired entry in `get()`, check the key again. If another fiber stored a fresh value during
  the destructor, reporting a miss would let `getOrCompute()` overwrite it.
- Expiry times use 64-bit integer nanoseconds. A TTL that would overflow the deadline is no expiry, and nothing changes before it is computed:
  `set()` never throws for a TTL and never loses the old value on a failure.
- A numeric string key becomes an int as an array key: `Cache\Local` takes keys from `Entry::$key`, never from
  the array, and the contract tests `'1'`, `'01'` and `'-1'`.
- Time is taken from `Thesis\Async\now()`, never from `hrtime()` or a wall clock: virtual time must move it.
- `Cache\Local` computes in the caller's fiber. A cancellation reaches only that caller
  and the computation it started. The fiber may reenter its key. Waiting for a child that needs to write the
  same key deadlocks. `tests/LocalLoadingTest.php` checks these guarantees.
- `get()` and a hit of `getOrCompute()` never wait for a load. `set()`, `delete()` and `take()` wait for another
  fiber to finish loading the same key. Otherwise a load could restore a stale value for a whole TTL.
  Cancellation while waiting skips the write. Rejected: shielding writes inside the cache would make an
  unbounded wait uncancellable. The caller can use `shield()`.
- `Cache\Local` uses one `KeyedMutex`. On every miss, reread the entry inside `synchronizedKey()` before
  computing. Another caller may have filled the key while this one waited.
  `set()`, `delete()` and `take()` use `isLocked()` to skip the lock on a free key. A key reserved for a waiter
  still counts as locked. Nothing may suspend between the check and completing a direct update.
  Destructors may suspend once the cache is consistent.
  Rejected: waking all waiters with a `Deferred`.
  Repeated misses with a zero TTL could overtake a queued writer forever and wake every waiter on each miss.
- Keep `Cache\Local` uncloneable. A shallow copy shares the LRU links, expiry heap and mutex.

## Decisions

- Keep `Thesis\Cache\Local` in `src/Local.php` and its helpers in `src/Local/Internal`. Other cache packages share
  the `Thesis\Cache\` prefix, so each needs its own namespace for internals.
- Let `KeyedMutex` manage the queue for each key. In 12 runs on PHP 8.6 aarch64, replacing a `Load` and
  `Mutex` per busy key cut the median cost of an uncontended miss without a TTL from 2.64 to 2.27 µs.
  With `PermitPool::$isLocked`, skipping the lock on a free key cut `set()` without a TTL from 2.16 to
  0.93 µs and `delete()` from 1.48 to 0.30 µs in 12 paired runs.
  Rejected: checking `isLocked()` to skip the second read on
  an uncontended miss. The extra branch changed the median cost by less than 1%.
- From amphp's `AtomicCache` we take the locked writes and the read again under the lock. Rejected:
  `null` as a miss, wrapping every failure
  in `CacheException` (the caller loses the type of the failure of its own `$compute`), a non-reentrant lock
  (a nested call of the same key deadlocks), `compute()` and `computeIfPresent()` until someone needs them.
- Rejected: sharing the first caller's result or exception directly with waiters. Its cancellation would fail
  every waiter. Running the computation in its own task would require an owner of background work.
- `tests/CacheContract.php` checks both plain and prefixed local caches. Keep it here because it uses
  virtual time and the base package has no async dependencies. It provides `createCache()`, `ttl()` for a store
  that expires on ticks (at least `sec(2)` then), `wait()` for a store on another clock under virtual time.
  Only what every cache must do, with string values, so a `Cache<string>` of a remote store passes as is.
  What one implementation adds (null, objects as they are, an exact TTL, eviction) stays in its test.
  It is in `tests/`, so only packages of the monorepo reach it (by `requireDev`): the archive has no `tests/`.
  Shipping it to third parties (`dist` or a package of its own) waits for one who needs it.
- `find()` returns the entry or null. A stored null is a hit and no value is reserved to signal a miss.
- `take()` and `delete()` remove the entry directly so neither promotes it in the LRU list. Only `take()`
  checks the removed entry's expiry to decide whether to return its value.
- Rejected: a sweep of all entries for expiry (on a timer, or once per as many writes as there are entries):
  a full cache of live entries would pay O(n) on a `set()` that has to evict. The heap costs O(log n) per entry
  with a TTL. Rejected: heap nodes that hold the entry strongly, they kept every replaced value until its TTL.
