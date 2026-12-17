# Duration strings

## Decimal nanoseconds

- Decimal nanosecond strings split at the last nine digits so both parts fit in int on either platform.
  The parser takes a string so callers can pass unvalidated input. The formatter returns a `numeric-string`.
  PHPStan’s `decimal-int-string` must fit in an integer array key, which a nanosecond count can exceed on 32-bit PHP.
  Rejected: optional BCMath for these conversions. The decimal split covers the full range by itself.

## Parsing and formatting units

- Follow only Go's `time.ParseDuration()` grammar. This one contract reads what `formatDuration()` writes
  and strings from Go services and Kubernetes. Accept `0` alone, units in any order, repeated units and `.5s`.
  Reject spaces, days (`1d`), `sec` and `min`. Invalid durations throw `Time\TimeException` as in
  `fromIso8601DurationString()`.
- `parseDuration()` converts each number with `FloatConversion::fromFloat()`, so `parseDuration('1.5h')`
  is `hours(1.5)` on both 64-bit and 32-bit PHP. Whatever `formatDuration()` writes comes back exactly.
  Its hours and minutes are whole and its seconds are below 60. Rejected: arithmetic in decimal digits
  (the digits times 6 or 36, then the point moved). It was exact for any length but took 35 lines
  for numbers of more than 15 significant digits that nobody writes.

## Checks against Go

- Runs against Go 1.26 confirmed that `formatDuration()` writes the string of `Duration.String()`.
  With `HalfAwayFromZero` and `TowardsZero`, `roundDurationTo()` matched `Duration.Round()` and
  `Duration.Truncate()` respectively (20_000 random durations each).
- On 200_000 random strings `parseDuration()` accepted and rejected the same strings as `time.ParseDuration()`.
  Values can differ. Go computes in int64 and drops a fraction of a nanosecond (`1.5ns` is 1 ns there, 2 ns here).
  Floats lose precision above 2^53 nanoseconds (`9223372035s` by 512 ns).
  The longest duration, `9223372035999999999ns`, is out of range here because its float is a nanosecond longer.
