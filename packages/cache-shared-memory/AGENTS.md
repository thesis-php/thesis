# thesis/cache-shared-memory

## Invariants that must not be broken

- A cache stores binary strings. Compare the full key even when the bucket matches. Never pass a length of zero
  to `shmop_read()`. It would copy everything from that offset to the end of the segment.
- A segment has a versioned 20-byte header and groups of four slots. A slot starts with a state byte,
  an 8-byte deadline, two 4-byte lengths and 16 bytes for the load token or the write timestamp.
  The key and value follow. Integers are big-endian. Change the magic when the layout or hashing changes.
- Clear the state before writing the payload and publish the state last. A killed writer can lose one entry.
  It must never leave a readable partial value. Readers take the same semaphore as writers.
- Keep the read and removal in `take()` under one semaphore. Delete only a ready entry. Deleting a reservation
  on a miss would prevent the loader from publishing its result.
- Reserve the system key and its 16 semaphore keys exclusively. The key fits in 27 bits so that the shard
  number fits in the low four bits of a positive System V semaphore key. PHP cannot create semaphores exclusively.
  Only the owner creating or recovering a cache rolls back semaphores on startup failure. Coordinate lifecycle
  operations externally. On destruction try every removal before reporting the first failure.
- Write the first header byte last. Until then, only the owner may finish creation with the original settings.
  A process can die before writing any bytes or during a copy. Check the size, the nonzero header bytes and
  the empty payload before recovery. Never reclaim a segment automatically. A blank segment has no owner marker.
- Acquire with the non-blocking flag. Contention returns false without a warning. A warning means a storage failure.
  Use the default PHP error handler during acquisition and restore the previous handler before waiting.
  A handler that consumes the warning leaves `error_get_last()` empty and would make the caller wait forever.
  Retry with cancellable delays outside the critical section. Never suspend or run user callbacks under a semaphore.
- Use the system monotonic clock. All processes must see the same deadlines even if one runs a virtual event loop.
  A positive TTL starts after both callbacks. Saturate overflowing deadlines at PHP_INT_MAX.
- A pending load reserves a slot until its lease expires. A write, deletion or eviction can revoke it sooner.
  Check the token under the semaphore before both publication and cleanup. A late owner must never resurrect
  invalidated data or clear another owner's reservation. A failed cleanup leaves the lease to expire.

## Decisions

- Fixed slots bound each lookup to four entries without a shared allocator. Choose a free or expired slot first,
  then the oldest completed write, then a reservation if all four slots are loading. Reads leave metadata alone.
- Use System V semaphores because the kernel undoes a dead process's acquisition. Rejected: holding a lock
  over the callbacks. This would block other keys in the shard and a suspended loader could stall writes indefinitely.
- Use a lease for computations and a scoped token to detect a load waiting for itself through another handle
  or a child task. Rejected: a process-local mutex. Independent CLI processes cannot share its wait queue.
- Extend the string contract tests from thesis/cache-local. List the contract and its helpers in `testFiles`
  for isolated tests. Workers inherit the test runner's working directory and use its `vendor/autoload.php`.
  Signal readiness over a socket only after the worker holds the semaphore or the reservation.
