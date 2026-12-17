# Synchronization and channels

## Shared wait queues and channel transfers

- Channel and semaphore queues advance the array cursor before removing the oldest waiter. Repeatedly searching
  for the first entry scans the holes left by earlier removals and takes quadratic time to drain a backlog.
- Every channel owns a buffer. A zero capacity prevents enqueueing. On PHP 8.6 aarch64 the empty queue added
  about 161 bytes per channel in a batch of 10,000 zero-capacity channels.
- A channel tracks delivery separately from the value. Both null and the shared `NULL_SENTINEL` object can be sent.
- On a channel, the first wake decides between transfer, close and cancellation. Once a peer takes a value,
  cancellation before the waiting fiber resumes must preserve the completed transfer.

## Mutexes and semaphores

- Keep synchronization in `Thesis\Async`. The workers in `each()` and `map()` use a mutex to advance a shared iterator,
  and the semaphore waits through the runtime's internal suspension. One package keeps the suspension API private.
  Use concrete classes for in-process synchronization. A distributed lock has different ownership and failure
  modes. A common interface would let a local lock silently replace coordination across processes.
- `Mutex` extends `Semaphore` and `KeyedMutex` extends `KeyedSemaphore`. Each supplies one permit to the parent
  constructor. This lets every semaphore caller accept a mutex without a union type or a separate wrapper.
  Keep `acquire()` and `synchronized()` final. Restrict each parent to its mutex with `@phpstan-sealed`.

## Permit handover and lock lifetime

- `Internal\PermitPool` reserves the released permit for its oldest waiter whose wake succeeds.
  If cancellation interrupts that wait after handover, the waiter passes the permit on before leaving.
  Queue suspensions directly and track only the permits handed over. A closure per blocked waiter cost about
  790 KiB for 1024 waiters on PHP 8.6 aarch64.
- Each successful `acquire()` returns a distinct `Lock`. It holds only its `PermitPool` and clears the reference
  before returning the permit. Release never suspends and needs no shield. Rejected: using the pool as the lock.
  Simultaneous holders need independent release state. An old lock must never release a newer holder's permit.
- A permit reserved for a woken waiter stays unavailable. Only returning a permit with no live waiter increments
  `PermitPool::$available`. When all permits are free, remove the pool from `Internal\PermitPools` to break
  the reference cycle. This also covers cancellation after the last handover without a separate waiter count.
- `Mutex::$isLocked` and `KeyedMutex::isLocked()` read `PermitPool::$isLocked`. A reserved permit counts
  as taken throughout handover. Checking an unused key returns false without creating a pool.
  Keep this check on mutexes. With several permits, a semaphore can have both holders and free permits.
- Keep `Lock` final with an `@internal` constructor. Only a pool issues a lock. A release closure added
  384 bytes per active key on PHP 8.6 aarch64 even when shared by all holders of the same key.
- `PermitPool::synchronized()` returns the permit in `finally` without allocating a `Lock`. Only nested calls
  on the same fiber and pool reuse a permit. Keep the fiber ID until the callback exits, then remove it before
  releasing the permit. A worker can run another task and a suspended fiber must be free to die.
  Rejected: copying a fiber's array of held keys on each nested call. At 1024 nested keys on PHP 8.6 aarch64,
  Tally measured 29.6 MB of peak heap with copies and 1.4 MB with a set of fiber IDs per pool.

## Deferred completion and retrying Once

- Use a `Deferred` to wake all waiters for a single event. `Once` shares a fresh completion signal for each
  contended attempt because cancellation may reopen initialization. Revisit public `suspend()` for a concrete use case.
- A producer completes its `Deferred` exactly once. Duplicate completion is a programming error.
- `Deferred` owns its pending suspensions until completion or until the caller leaves the wait.
- Only `Cancelled` escaping the callback can reopen a retryable `Once`. A nested `OnceCancelled` is a cached failure.
