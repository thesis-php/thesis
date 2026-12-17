# Timestamps, clocks and elapsed time

## Shifting and rounding timestamps

- `durationBetween()`, `shiftTime()` and `roundTimeTo()` use timestamps so DST changes leave elapsed time
  unchanged. `roundTimeTo()` counts multiples from 1970-01-01 00:00:00 UTC. A window of `hours(24)` starts
  at UTC midnight in any time zone. Calendar days can vary in length.
- Go's `Time.Truncate()` counts from year 1, 719_162 days earlier. A run of Go 1.26 confirmed the documented
  behavior. Units dividing a day give the same result. Other units such as `hours(7)` or a week can differ.
  Weeks start on Thursday here and Monday in Go. See the [rounding rules](arithmetic.md) for the algorithm.
- `shiftTime()` drops nanoseconds toward zero and takes the time first, as `multiply()` takes the duration first.
  Rejected: `after()`/`before()`, which break that order, `plus()`/`minus()`, two functions for one operation,
  and `fromInterval(\DateInterval)`, whose day is a calendar day.

## Limits of timestamp arithmetic

- Accepted: on 32-bit a timestamp beyond ±2^53 seconds (year ±285 million) is a float that can be off by a
  second in `durationBetween()` and `shiftTime()`. Exact int64 arithmetic on strings would add code for
  dates nobody uses.
- Accepted: even on 64-bit, within 512 seconds of either end of int64 timestamps (year ±292 billion),
  `roundTimeTo()` can miss the intended multiple of the unit. A doubled multiple overflows to the float 2^63,
  which compares equal to any int that close to `PHP_INT_MAX`. Beyond these limits `shiftTime()` returns a
  wrong time or fails with the error of `modify()`. The docblocks and [README](../README.md#dates-and-clocks)
  describe both limits.
  Rejected: range checks for these impractical dates. They need a `PHP_INT_SIZE` branch because a float
  indicates overflow on 64-bit and represents a timestamp on 32-bit. Even `DateTimeImmutable::add()`
  wraps around there.

## PSR-20 clocks and monotonic time

- Keep `WallClock` and `FrozenClock` here because clocks and durations work together (`$clock->advance(sec(30))`)
  and `psr/clock` supplies only the interface. Move `FrozenClock` only on request. An implicit tick would make
  tests depend on call order.
- `Stopwatch` exposes only elapsed durations. It reads the clock through `monotonicTime()`, which uses
  the seconds and nanoseconds of `hrtime()` for precision on 32-bit PHP.
  Use `Stopwatch::start()` as the single entry point. Its name makes clear when timing begins.
  On `restart()`, one clock reading starts both the total and the first lap so the laps still partition the total.
