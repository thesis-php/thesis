# Timers and virtual time

## Loop clock and pacing

- The internal `LOOP` constant is a lazy proxy for the single `Loop` that drives all runs.
  Overlapping `virtualTime()` calls share one clock. Run the body in the caller.
  Count active calls because tasks can exit in any order. The first freezes the clock and the last resumes it
  at the reached reading.
  Both switches preserve pending work and timer deadlines.
- A pacer tracks the last tick and its count. Changing clocks preserves the tick and its budget.
  Tick labels advance from `a` with `str_increment()`. An integer would overflow after about 2.15 billion ticks
  on 32-bit PHP. A resumed caller spends a slot if one is still available.

## Deadlines, watchdogs and cancelled timers

- Watchdogs share the timer heap and clock. Track their IDs so a diagnostic timer alone cannot mask deadlock.
- Keep all timers in one heap. Negate each deadline to give earlier deadlines higher priority.
  Rejected: keeping the earliest timer outside the heap. It saved about 0.1 µs when arming and cancelling
  a lone timer on PHP 8.6 aarch64, but added a second registration path with no consistent gain for `timeout()`.
  SPL compares priorities internally. A PHP comparator costs a call for each comparison in the heap.
- The timer heap stores deadlines and IDs. The handler table contains only live timers.
  Remove the handler entry before releasing its last reference. Its destructor can throw or reenter the timer queue.
- Looking up the next timer discards cancelled entries at the top. A live deadline can keep others below it,
  so rebuild a large heap when cancelled entries outnumber live timers. Check once after each expiry batch,
  including when a callback throws.

## Polling and expiry

- The loop gives its timer queue absolute deadlines. For a timer wait, the loop polls for the remaining
  duration on real time. On virtual time it polls with zero timeout and advances the clock to the deadline
  only when the poll found no ready stream or signal.
- Skip the clock read for timer expiry when the heap is empty. Check the heap itself because expiry
  also removes cancelled entries.
- A non-positive delay uses the current time as its deadline and still goes through the timer queue.
  A wait adds a one-shot timer through the loop and cancels its ID in `finally`.
  Cancelling a timer after it has run or been cancelled is safe.
- Release the expiry handler when the timer fires even if the body is still waiting.
  The timer queue cannot be cloned because its heap and handlers belong together.
- Bound each expiry batch by the number of active timers at its start. On virtual time a callback can
  schedule another timer due at the same instant forever and starve the ready queue.
  Release each expiry handler before firing the next timer. A destructor can cancel that timer.

## Delays

- A zero delay yields to other ready tasks. Timer expiry queues the waiting fiber for the loop to resume.
- A delay passes its suspension directly to the timer. On expiry the queue calls its `wake()` method.
  On PHP 8.6 aarch64 this saved 384 bytes per armed timer in isolation and 448 bytes per sleeping task
  with 1024 concurrent delays. In paired runs it cut wall time per zero delay by 5% with one task
  and 8% with 128 tasks.
