# Duration arithmetic, conversions and rounding

## Multiplication and ratios

- Keep `multiply()` alongside `multiplyBy()`. Only the function accepts float and negative factors.
  A float factor multiplies the float nanoseconds. Above 2^53 (104 days) rounding the nanoseconds can change
  the duration even in `multiply($duration, 1.0)`. Between 2^52 and 2^53 a half goes to the even nanosecond.
  Rejected: naming it `multiplyBy()` would give two contracts the same name. The method throws on a negative
  factor, and `multiplyBy($delay, 2)` reads as multiplying by `$delay`.
  Rejected: a `\RoundingMode` here. The result rounds to a nanosecond as in `sec(1.5)`. A mode matters when
  converting to an API's units (`toMs()`). An optional mode could be added later without a break.
- On both 64-bit and 32-bit PHP, `ratio()` divides float nanoseconds (`toNsFloat()`). Below 2^53 (104 days)
  both operands are exact. The quotient is the nearest float, so durations that divide evenly give a whole
  number that survives an `(int)` cast.
  Rejected: `toSecFloat($a) / toSecFloat($b)` rounds three times. `ratio(sec(0.3), sec(0.1))` was
  2.9999999999999996 and its floor lost an interval. Rejected: `intdiv()` and `%` on int nanoseconds.
  They stay exact above 104 days too, but those values do not fit on 32-bit.
- A zero divisor throws the `\DivisionByZeroError` of `/` itself, as `divideBy(0)` does.
  Rejected: returning `INF` and `NAN` as `fdiv()` does. A progress calculation could continue silently with `NAN`.
  Zero divided by a negative duration gives `-0.0` as in `/`. This does not justify a separate branch.

## Converting to whole units

- `toNs()` is exact. Integer conversions that round require a `\RoundingMode` with no default.
  Round a timeout, TTL or interval up when an API takes whole units. Dropping a fraction causes early
  expiry and `0` means "no limit" in curl, Postgres and AMQP heartbeats. Round elapsed time toward zero.
  The caller of `toMs()` makes the same choice as consumers that round internally
  (`Io\Poll::wait()`, Go netpoll, tokio). A default hides this choice.
  Rejected: `TowardsZero` by default as in the getters of Go, Java and Rust. No monorepo caller used it.
  Rejected: a function per direction. `\RoundingMode` already names them.
  A default could be added later without a break.
- Every integer in the [Timeouts and TTLs table](../README.md#timeouts-and-ttls) rounds up.
  Check each new row against the source or by running it, as for the existing rows. Documentation alone
  misses details. The curl handlers of Guzzle and Symfony HttpClient multiply float seconds by 1000 for
  `curl_setopt()`, which truncates (0.9 ms is no limit). The meaning of `PDO::ATTR_TIMEOUT` depends on the driver.

## Converting to floats

- Give every unit a separate float conversion (`toMsFloat()`).
  Rejected: returning a float from `toMs($duration)` without a `\RoundingMode` and an int with it
  (as in `toMilliseconds($precision)` of `thesis/time-span`). Forgetting the mode would no longer raise
  `ArgumentCountError`. Instead, `sprintf('%d')`, `(int)` and coercive int parameters would silently truncate the
  float. The result type would depend on an argument.
- Divide nanoseconds once. Dividing float seconds by 60 rounds twice and was off by a unit in the last place
  for a quarter of the durations with a fraction. `toMinutesFloat(minutes(0.009))` gave `0.009000000000000001`.
  Above 2^53 nanoseconds (104 days) a float loses precision. Keep whole units exact and divide only the fraction.
  This rarely costs an ulp (above 2^53 µs, 285 years, for `toUsFloat()`).
  Rejected: the nearest float there too. It needs integer arithmetic wider than 64 bits for impractical durations.

## Rounding durations and timestamps to a unit

- `roundDurationTo()` and `roundTimeTo()` round to multiples of positive units, including `ms(1500)`,
  as in Go's `Duration.Round()` and `Time.Truncate()`. Require a `\RoundingMode` as for integer conversions.
  Avoid per-direction functions such as `truncate()` and `floor()`. Throw `\ValueError` for an invalid unit.
  Rejected: returning the duration unchanged for a non-positive unit as Go does. It hides a configuration error.
  An out-of-range result throws `Time\TimeException` where Go returns its longest duration.
- Keep separate functions. A `Duration|\DateTimeImmutable` union could be added later but could not be narrowed.
  A timestamp requires whole microseconds in the unit and its sign depends on the side of 1970.
  See [timestamp arithmetic](clocks.md) for the origin and limits.
- Both functions find the remainder by doubling the unit (`Internal\Rounding::step()`). This works for durations
  and timestamps on both 64-bit and 32-bit. An int holds 2.1 seconds of nanoseconds on 32-bit and a timestamp
  only until 2262 on 64-bit. The quotient can overflow too. Up to 63 doublings cost 5 to 15 µs per call.
  Not tried: dividing int nanoseconds first where both fit. This needs a benchmark and leaves only the 32-bit
  tests exercising doubling.
