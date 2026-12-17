# thesis/time

This package provides PHP 8.6's `Time\Duration` on PHP 8.2 to 8.5. It also provides duration helpers
and PSR-20 clocks on both 64-bit and 32-bit PHP. A duration has no calendar units, even days.
Read the [`Time\Duration` RFC](https://wiki.php.net/rfc/duration_class) for the class.

## Topics

Read each applicable topic before changing or reviewing the code or its tests.

- [Duration helpers](agents/api.md) covers function names, factories, signs, errors, comparisons and `ZERO_DURATION`.
- [The polyfill](agents/polyfill.md) covers loading, native compatibility, ISO 8601, serialization and fuzz tests.
- [Arithmetic and conversions](agents/arithmetic.md) covers multiplication, ratios, precision, rounding modes,
  rounding durations or timestamps to a unit and the README table of timeouts and TTLs.
- [Duration strings](agents/strings.md) covers decimal nanoseconds, parsing, formatting and checks against Go.
- [Clocks and timestamps](agents/clocks.md) covers date operations, timestamp limits, PSR-20 clocks,
  monotonic time and `Stopwatch`.

## PHP 8.2.2 and later

- The package runs on PHP 8.2.2+ and the monorepo on 8.6. Debian 12, our main 32-bit system, ships 8.2
  (Debian LTS until 2028). PHP versions below 8.2 lack `readonly` classes and Testo.
  The [manifest](package.php) names the bug that requires 8.2.2. CI runs only the latest patch of each minor.
  Check a patch bound by hand on its image (`php:8.2.0-cli-alpine`).
- PHP 8.2 syntax and APIs take precedence over [the shared PHP rules](../../agents/php.md), including in tests.
  Avoid typed class constants (a manifest `RectorSkip`), `public private(set)`, `new X()->call()`
  (a variable keeps the fixer from making it), `getMicrosecond()` and non-constant initializers of `static` variables.
  PHPStan and Rector use the monorepo's PHP and miss these. Run `make test-alone P=time` on 8.2 to 8.5 to catch them.
- Before 8.4, `round()` gives wrong results for floats. Use `Internal\FloatConversion::roundHalfAwayFromZero()`.
  Its docblock explains why it is exact. `DurationFactoriesTest` pins the result.
- Below 8.4 `symfony/polyfill-php84` supplies only the `\RoundingMode` enum.
  Skip the test comparing our rounding with `round()` there.

## 32-bit PHP

- Keep the package free of [`php-64bit`](../../agents/platform.md). On 32-bit the class ends at `PHP_INT_MAX`
  seconds (about 68 years) and never throws "Integer Overflow" because the factor and seconds are below 2^31.
  Check `PHP_INT_SIZE` only in `MAX_SECONDS`, messages and `exceedsUint64()`. Share the rest across platforms.
- Compute in seconds and nanoseconds. An int holds only 2.1 seconds of nanoseconds on 32-bit.
  Use doubling and binary division for products wider than int (`multiplyBy()`, `divideBy()`).
  Integer conversions round by the remainder (`Internal\Rounding::roundQuotient()`), never through a float.
- An overflowing int becomes a float. Reject it or check its range at an `int|float` parameter
  (polyfill constructor, `fromParts()`, `Rounding::roundQuotient()`). With a local variable PHPStan types
  `int * int` as `int` and reports `is_float()` as always false.
  PHPStan accepts any int as a float, so it misses `non-negative-int` violations like `new self(-1, 0, false)`.
  Assert the range where a value can go below zero (`subtractMagnitudes()` in the polyfill).
  PHPStan checks ranges on `int` parameters such as `$nanoseconds`.
- Use `Internal\timestamp()` for timestamps and `Internal\whole()` to format them.
  Their docblocks explain why `getTimestamp()` and `%s` fail here.
- Integer `to*()` conversions throw `Time\TimeException` for magnitudes above `PHP_INT_MAX`, possible only on 32-bit.
  `toNs(ns(PHP_INT_MIN))` throws too. One value does not justify a branch. The `to*Float()` conversions never throw.
  This is why `toNsFloat()` exists even though `toNs()` is exact on 64-bit.

## Tests

- Group function tests by purpose. Keep separate groups for factories, unit conversions, arithmetic,
  rounding durations, parsing and formatting, date and time operations, and sleep.
- Use `Assert::equals()` for loose equality. The fixer turns `==` into `===`, which can pass by accident
  since PHP 8.6 caches the last duration.
- Run `PHP_VERSION=8.2 ARCH=386 make test-alone P=time` on the official image. Ours has no i386 build.
  Omit `PHP_VERSION` on 8.6, where `DurationFuzzTest` compares with the 32-bit class.
  Testo supports 32-bit since 0.10.60, hence the constraint. Earlier versions ordered interceptors
  by numbers above 2^31 (php-testo/testo#418).
- A literal above 2^31 is a float on 32-bit. Give each platform's bounds their own provider
  (`factoriesOf32Bits()`) with values from that platform's class.
- The sleep interruption test uses a real `SIGALRM` and requires ext-pcntl. The official 32-bit image omits it.
