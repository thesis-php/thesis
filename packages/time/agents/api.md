# Duration helpers and function names

## Names at the call site

- Use functions. `Time\Duration` is final and a wrapper like the old `thesis/time-span` adds a second duration
  type at every boundary.
- Use short names as in Go. `ns()` through `hours()` create durations and `to*()` converts them.
  Spell out a unit in the plural because it takes an amount (`minutes(1.5)`).
  Prefer `toMs()` over `inMs()` or `asMs()` because `to` suggests a conversion that might lose precision.
- An imported PHP function lacks Go's `time.` prefix and the reader cannot see the argument types at the call.
  A unit identifies time (`sec()`, `toMs()`). Arithmetic means the same for any quantity, so keep
  `multiply()`, `ratio()` and `isZero()` bare.
- When a name has another reading, name the subject, as `thesis/formatter` does with `formatValue()`.
  Use `parseDuration()`, `formatDuration()`, `roundDurationTo()`, `roundTimeTo()`, `durationBetween()` and
  `shiftTime()`. In Carbon and SQL, `between()` checks a range. A shift could mean `array_shift()` or a bit shift.
  Keep the two families consistent. `duration()` and `durationBetween()` make a duration.
  `shiftTime()` and `roundTimeTo()` return a time.
- Rejected: dropping the subject when parameter types imply it (`between()` for two times).
  Readers cannot see the types. Rejected: the subject in every name (`multiplyDuration()`, `isZeroDuration()`).
  It adds length without resolving ambiguity. Rejected: `elapsed()` for `durationBetween()`.
  It suggests the time until now, which needs a clock, and the result may be negative.
- Rejected: a namespace `Thesis\Time\Duration\` for the functions of a duration. PHP imports a function
  by its short name, so `multiply` still collides with any other `multiply`, and a call with a prefix
  (`Duration\multiply()`) needs `use Thesis\Time\Duration`, a fatal error next to `use Time\Duration`.
- Avoid built-in names (`min()`, `floor()`, `round()`). Importing such a function shadows the built-in
  throughout the file and silently ignores extra arguments. Hence `minutes()`.
  `sleep(Duration)` is the exception. Call it as `Time\sleep($duration)` to keep PHP's `sleep(int)` available.

## Factory inputs and failures

- The class factories reject negative inputs. The functions accept them because `sub()`, `negate()` and
  `durationBetween()` can already give negative durations. `shiftTime($now, sec(-30))` is simpler than
  negating the argument with `sec(30)->negate()`. A caller that needs a positive duration, such as a timeout,
  checks `$duration > ZERO_DURATION`.
- Throw `Time\TimeException` for out-of-range results as the class does, so callers handle one exception type.
  Throw `\ValueError` only for `NAN` and `INF` inputs. The docblock of `Internal\FloatConversion::fromFloat()`
  explains how it tells these failures apart. `multiply()` passes the factor.

## Comparing durations and testing for zero

- `Thesis\Time\ZERO_DURATION` gives callers a zero duration, including as a parameter default. Define it in
  `src/api.php` after requiring the polyfill loader. Use `isZero()` to check a value.
  `=== ZERO_DURATION` compares object identity and can pass by accident because PHP 8.6 caches the last duration.
- Use the class's `$negative` and PHP's comparisons `<`, `>`, `<=>`, `min()`, `max()` and `sort()`.
  `DurationTest` pins the behavior on both PHP 8.6 and the polyfill. PHPStan infers `Time\Duration` for the
  selected duration. Rejected, removed in 0.4: `isPositive()`, `isNegative()`, `shortest()`, `longest()`.
  `isZero()` stays because the fixer would turn `==` into `===`.
