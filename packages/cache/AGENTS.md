# thesis/cache

Keep the contract and decorators independent of any runtime. PHP 8.6 supplies `Time\Duration` directly.

## Invariants that must not be broken

- A TTL is `?Time\Duration`: null keeps the entry, zero or negative deletes it (as in PSR-16).
  `getOrCompute()` accepts a TTL callback. Run it once per successful computation, even in `Cache\None`.
  A hit skips both callbacks.
- Use the default of `get()` and `take()` to distinguish a miss from a stored null. A cached null is a hit.
- Each store implements `take()` atomically. Decorators must delegate it in one call. A separate `get()` and
  `delete()` can return the same entry twice or delete a newer write.

## Decisions

- Use short names under `Thesis\Cache` so one `use Thesis\Cache;` covers the contract and classes
  such as `Cache\None`, `Cache\Prefixed` and `Cache\Local` without repeating `Cache`.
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
- Rejected: a generic loading decorator. `Cache\Local` already coordinates its callers, and a local mutex
  cannot coordinate processes that share a remote store.
  Rejected: a function `getOrCompute($cache, ...)` with a mutex per cache in a `WeakMap`. A direct
  `$cache->delete()` would bypass the lock, and a second function for it would be forgotten.
- `Cache\Prefixed` prepends the prefix as is: no separator of its own (the store may have a convention) and no check
  that prefixes of one store do not collide. The prefix is a `public readonly` property, not a getter
  (`getKeyPrefix()` of amphp).
- `Cache\Prefixed` delegates loading with the prefixed key so the store coordinates it with writes to the same key.
  The callback receives the original key so a repository lookup never sees the storage prefix.
- `Cache\None` calls the callback on every lookup without coordination. Its tests do not extend `CacheContract`
  because the contract tests read back stored values.
- `Cache\Serialized` keeps cache operations final so each format shares the same TTL and loading logic.
  Subclasses implement `serialize()` and `deserialize()`. Keep the computed value local to each call so
  the TTL callback and the caller get the original object. A computed null also skips decoding.
  Decode only after the atomic `take()`. Restoring an entry on failure could overwrite a newer write.
- Use `Cache\PhpSerialized` only with trusted stores. Catch `E_WARNING` around `unserialize()` because
  false is a valid value and PHP can return a value despite trailing bytes. A local handler keeps
  the cache contract free of runtime dependencies. Hooks must run synchronously because the temporary
  error handler is shared by all fibers.
  Rejected: `@unserialize()` with `error_get_last()`. If the application's handler returns true for
  the warning, PHP records no error. Corrupt data can then look like a cached false or a valid prefix.
- Taken from amphp later, when a store needs it: `compute()` (an atomic read-modify-write)
  and a marker interface for failures of a store.
  Rejected: `StringCache` and its adapter (it is `Cache<string>`), `delete(): ?bool`, iteration of `Cache\Local`
  (it exposes the internals; `Countable` is taken, for tests and metrics), `ForbidCloning`/`ForbidSerialization`.
