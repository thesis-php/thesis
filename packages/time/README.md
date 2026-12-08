<!-- #region title -->
# Thesis Time
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/time/php)](https://packagist.org/packages/thesis/time)
[![Release](https://img.shields.io/github/v/release/thesis-php/time)](https://github.com/thesis-php/time/releases)
[![License](https://img.shields.io/packagist/l/thesis/time)](https://github.com/thesis-php/time/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=time)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/time/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dtime)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=time)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/time/)

> This read-only repository mirrors
> [`packages/time`](https://github.com/thesis-php/thesis/tree/main/packages/time).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Thesis Time provides a [`Time\Duration`](https://www.php.net/time-duration) polyfill and helpers for timeouts and
elapsed time.

```php
use Thesis\Time\{FrozenClock, Stopwatch};
use function Thesis\Time\{durationBetween, formatDuration, ms, multiply, parseDuration, shiftTime, sleep, toMs};

$delay = parseDuration('1.5ms');
$retryDelay = multiply($delay, 2);
echo formatDuration($retryDelay); // 3ms
echo toMs($delay, \RoundingMode::PositiveInfinity); // 2

$clock = new FrozenClock(new \DateTimeImmutable('12:00:00 UTC'));
$deadline = shiftTime($clock->now(), $retryDelay);
$clock->advance(ms(1));
echo formatDuration(durationBetween($clock->now(), $deadline)); // 2ms

$watch = Stopwatch::start();
sleep($delay);
echo formatDuration($watch->elapsed()); // actual time spent waiting
```

## Installation

```shell
composer require thesis/time
```

This package requires PHP 8.2.2+ and runs on 32-bit and 64-bit PHP without extensions.
Below PHP 8.4 [`\RoundingMode`](https://www.php.net/enum.roundingmode) comes from
[symfony/polyfill-php84](https://packagist.org/packages/symfony/polyfill-php84).

## Time\Duration polyfill

[`Time\Duration`](https://www.php.net/time-duration) represents a span of time, such as a timeout or a delay, with
nanosecond precision.
PHP 8.6 provides [`Time\Duration`](https://www.php.net/time-duration) and
[`Time\TimeException`](https://www.php.net/time-timeexception). On PHP 8.2 to 8.5, `thesis/time` provides the same API.
The [PHP RFC](https://wiki.php.net/rfc/duration_class) describes the full class.

```php
use Time\Duration;

$ttl = Duration::fromMinutes(5);
$timeout = Duration::fromSeconds(1, nanoseconds: 500_000_000);
$delay = Duration::fromIso8601DurationString('PT1M30S');

$ttl->add($timeout);
$ttl->sub($timeout);
$timeout->multiplyBy(3);
$timeout->divideBy(2);
$timeout->negate();
$timeout->absolute();

Duration::compare($ttl, $timeout); // 1
$timeout < $ttl; // true

$timeout->seconds; // 1
$timeout->nanoseconds; // 500000000
$timeout->negative; // false
```

PHP's built-in [`Time\Duration`](https://www.php.net/time-duration) class accepts only non-negative integers in its unit
factories
([`fromNanoseconds()`](https://www.php.net/time-duration.fromnanoseconds),
[`fromMicroseconds()`](https://www.php.net/time-duration.frommicroseconds),
[`fromMilliseconds()`](https://www.php.net/time-duration.frommilliseconds),
[`fromSeconds()`](https://www.php.net/time-duration.fromseconds),
[`fromMinutes()`](https://www.php.net/time-duration.fromminutes) and
[`fromHours()`](https://www.php.net/time-duration.fromhours)).
The class has no method to convert a duration back to a number. The [functions](#functions) in `thesis/time` let you
create durations from signed values and convert them to numbers.

The range is about ±292 years on 64-bit PHP and ±68 years on 32-bit PHP.
An out-of-range duration throws [`Time\TimeException`](https://www.php.net/time-timeexception).

Tests run the same operations on the polyfill and the built-in class with random inputs and compare their results
and exception messages.

### What differs

- [`var_dump()`](https://www.php.net/var_dump) and an `(array)` cast show two additional private properties.
- Reflection exposes [`__serialize()`](https://www.php.net/language.oop5.magic#object.serialize).
- The polyfill's methods ignore extra arguments.
- Passing `null` to an `int` parameter throws a [`TypeError`](https://www.php.net/TypeError) even in coercive mode.

## Functions

### Creating

Unlike the factories of the class, the functions take a negative value, and all but `ns()` a float,
rounded to the nearest nanosecond, half away from zero.

```php
use function Thesis\Time\{duration, hours, minutes, ms, ns, sec, us};

ns(15);
us(1.5);
ms(-250);
sec(90);
minutes(1.5);
hours(0.25);

duration(minutes: 1, sec: 30); // the sum of the parts
```

A value out of range throws [`Time\TimeException`](https://www.php.net/time-timeexception),
[`NAN`](https://www.php.net/math.constants#constant.nan) and [`INF`](https://www.php.net/math.constants#constant.inf)
throw [`\ValueError`](https://www.php.net/ValueError).

Use `Thesis\Time\ZERO_DURATION` for a zero duration, including as a parameter default:

```php
use Time\Duration;
use const Thesis\Time\ZERO_DURATION;

function retry(Duration $delay = ZERO_DURATION): void
{
    // ...
}
```

To let PHPStan infer [`Time\Duration`](https://www.php.net/time-duration) for `ZERO_DURATION`, install
[thesis/phpstan-extension](https://github.com/thesis-php/phpstan-extension).

### Converting to int

```php
use function Thesis\Time\{sec, toHours, toMinutes, toMs, toNs, toSec, toUs};

$duration = sec(90.5);

toNs($duration);                                    // 90500000000
toUs($duration, RoundingMode::TowardsZero);         // 90500000
toMs($duration, RoundingMode::TowardsZero);         // 90500
toSec($duration, RoundingMode::TowardsZero);        // 90
toSec($duration, RoundingMode::PositiveInfinity);   // 91
toMinutes($duration, RoundingMode::TowardsZero);    // 1
toHours($duration, RoundingMode::PositiveInfinity); // 1
```

`toNs()` is exact. The others take a [`\RoundingMode`](https://www.php.net/enum.roundingmode) and have no default: the
right one depends on what the number
means. Round a timeout, a TTL or an interval up with [`PositiveInfinity`](https://www.php.net/enum.roundingmode), so
that it never expires early and a positive
one never becomes the `0` that many APIs take as "no limit", see [the table](#passing-to-other-apis) below.
A deadline that has passed still gives `0` or less: take [`max(1, ...)`](https://www.php.net/max) or check it with
`$remaining > \Thesis\Time\ZERO_DURATION` first.
Drop the fraction of elapsed time with [`TowardsZero`](https://www.php.net/enum.roundingmode).

On 64-bit PHP every duration fits in an int of any unit, nanoseconds too. On 32-bit PHP an int holds 2.1 seconds
of nanoseconds, 35 minutes of microseconds, 24 days of milliseconds, and a larger result throws
[`Time\TimeException`](https://www.php.net/time-timeexception).
The float conversions never throw.

### Converting to a nanosecond string

`toNsString()` writes an exact decimal count of nanoseconds on both 32-bit and 64-bit PHP.
`fromNsString()` accepts ASCII digits with an optional leading `+` or `-` and any number of leading zeros.
Invalid input and values outside the platform's duration range throw
[`Time\TimeException`](https://www.php.net/time-timeexception).

```php
use function Thesis\Time\{fromNsString, toNsString};

toNsString(fromNsString('-003000000001')); // '-3000000001'
toNsString(fromNsString('-0'));            // '0'
```

### Converting to float

```php
use function Thesis\Time\{sec, toHoursFloat, toMinutesFloat, toMsFloat, toNsFloat, toSecFloat, toUsFloat};

$duration = sec(90.5);

toNsFloat($duration);      // 90500000000.0
toUsFloat($duration);      // 90500000.0
toMsFloat($duration);      // 90500.0
toSecFloat($duration);     // 90.5
toMinutesFloat($duration); // 1.5083333333333333
toHoursFloat($duration);   // 0.025138888888888888
```

For APIs that take float seconds, like the timeout of
[`stream_socket_client()`](https://www.php.net/stream_socket_client), and for metrics and logs.
The result is the float nearest to the duration up to 104 days (2^53 nanoseconds), and at most a unit
in the last place off above. `toNsFloat()` is for 32-bit PHP, where `toNs()` throws.

### Monotonic time

`monotonicTime()` calls PHP's [`hrtime()`](https://www.php.net/hrtime) and returns the time since the monotonic clock's
arbitrary origin as a [`Time\Duration`](https://www.php.net/time-duration).
Subtract two readings to measure elapsed time. For lap times, use a [stopwatch](#stopwatch).

```php
use function Thesis\Time\monotonicTime;

$start = monotonicTime();
$records = readRecords();
$elapsed = monotonicTime()->sub($start);
```

### Sleeping

`Thesis\Time\sleep()` blocks the current thread for the given duration. If a signal interrupts the wait,
it sleeps for the remaining time. Zero and negative durations return immediately.

```php
use Thesis\Time;

Time\sleep(Time\ms(250));
```

Use `Time\sleepUntilSignal($duration)` when a signal handler needs to wake the caller. It returns the remaining
duration after an interruption, or `Time\ZERO_DURATION` when the wait completes or the input is zero or negative.

### Passing to other APIs

What to pass where a timeout or a TTL is a number, and what `0` means there: rarely "at once".

| Where                              | Pass                                              | `0` means                   |
|------------------------------------|---------------------------------------------------|-----------------------------|
| curl, [`CURLOPT_TIMEOUT_MS`](https://www.php.net/curl.constants#constant.curlopt-timeout-ms)         | `toMs($timeout, RoundingMode::PositiveInfinity)`  | **no limit**                |
| curl, [`CURLOPT_CONNECTTIMEOUT_MS`](https://www.php.net/curl.constants#constant.curlopt-connecttimeout-ms)  | `toMs($timeout, RoundingMode::PositiveInfinity)`  | the default, 300 seconds    |
| Guzzle, `timeout`                  | `toSecFloat($timeout)`                            | **no limit**                |
| Guzzle, `connect_timeout`          | `toSecFloat($timeout)`                            | 300 seconds                 |
| Symfony HttpClient, `max_duration` | `toSecFloat($timeout)`                            | **no limit**                |
| Symfony HttpClient, `timeout`      | `toSecFloat($timeout)`                            | times out at once           |
| PDO, [`PDO::ATTR_TIMEOUT`](https://www.php.net/pdo.constants#pdo.constants.attr-timeout)           | `toSec($timeout, RoundingMode::PositiveInfinity)` | **no limit**, not in SQLite |
| [`stream_set_timeout()`](https://www.php.net/stream_set_timeout)             | `toUs($timeout, RoundingMode::PositiveInfinity)`  | a read does not wait        |
| PSR-16, `$ttl`                     | `toSec($ttl, RoundingMode::PositiveInfinity)`     | the item is deleted         |
| Postgres, `statement_timeout`      | `toMs($timeout, RoundingMode::PositiveInfinity)`  | **no limit**                |

- **curl.** [`CURLOPT_TIMEOUT`](https://www.php.net/curl.constants#constant.curlopt-timeout) and
  [`CURLOPT_CONNECTTIMEOUT`](https://www.php.net/curl.constants#constant.curlopt-connecttimeout) take whole seconds:
  `toSec()` with the same mode.
- **Guzzle, Symfony HttpClient.** Float seconds need no mode, but with curl both turn them into whole milliseconds
  and drop the fraction: 0.9 ms becomes `0`, no limit. Where a timeout can be that short (the time left
until a deadline), pass [`max(0.001, toSecFloat($timeout))`](https://www.php.net/max). `timeout` of Symfony limits the
wait between
  two chunks, the whole request is limited by `max_duration`.
- **PDO.** The time to connect in MySQL and Postgres, where `0` waits as long as the system does. In SQLite
  the wait for a locked database, where `0` fails at once.
- **[`stream_set_timeout()`](https://www.php.net/stream_set_timeout).** The microseconds, with `0` seconds before them:
  PHP carries whole seconds over,
  `stream_set_timeout($stream, 0, toUs($timeout, RoundingMode::PositiveInfinity))`. No limit is `-1` second.
- **PSR-16.** A negative TTL deletes the item too, `null` is the default TTL of the cache.
- **Postgres.** A number without a unit is milliseconds, also in `lock_timeout`
  and `idle_in_transaction_session_timeout`.

### Checking, comparing, multiplying, dividing

```php
use function Thesis\Time\{isZero, multiply, ratio};
use const Thesis\Time\ZERO_DURATION;

isZero($duration);
$duration->negative;
$duration > ZERO_DURATION;
$elapsed >= $timeout;

min($a, $b, $c);
max($a, $b, $c);

multiply($delay, 2); // exact
multiply($delay, 1.5); // rounded to the nearest nanosecond
multiply($delay, -1);

ratio($elapsed, $total); // 0.25, a progress
ratio($cpuTime, $elapsed); // 0.8, a load
(int) ratio($elapsed, $interval); // the intervals that have passed
```

[`<`](https://www.php.net/language.operators.comparison), [`<=`](https://www.php.net/language.operators.comparison),
[`>`](https://www.php.net/language.operators.comparison), [`>=`](https://www.php.net/language.operators.comparison) and
[`<=>`](https://www.php.net/language.operators.comparison) compare durations by value, on PHP 8.6 and with the polyfill,
and so do [`min()`](https://www.php.net/min), [`max()`](https://www.php.net/max) and
[`sort()`](https://www.php.net/sort) of PHP.

`$duration == ZERO_DURATION` checks whether the duration is zero. `$duration === ZERO_DURATION` checks object identity
and can return `false` for a zero duration. Prefer `isZero($duration)`, especially when a tool such as
PHP CS Fixer rewrites [`==`](https://www.php.net/language.operators.comparison) to
[`===`](https://www.php.net/language.operators.comparison).

`ratio()` divides a duration by a duration, which the class does not. The result is the float nearest
to the quotient while both are up to 104 days, so durations that divide evenly give a whole number.
A zero divisor throws [`\DivisionByZeroError`](https://www.php.net/DivisionByZeroError).

### Rounding

```php
use function Thesis\Time\{formatDuration, minutes, ms, roundDurationTo};

formatDuration($elapsed); // 1.234567891s
formatDuration(roundDurationTo($elapsed, ms(1), RoundingMode::HalfAwayFromZero)); // 1.235s

roundDurationTo($timeout, minutes(1), RoundingMode::PositiveInfinity);
```

`roundDurationTo()` rounds a duration to a multiple of a unit, like `Duration.Round()` and `Duration.Truncate()` of Go.
The unit is any positive duration, `ms(1500)` too, anything else throws [`\ValueError`](https://www.php.net/ValueError).
The [`\RoundingMode`](https://www.php.net/enum.roundingmode)
has no default, as in the [conversions to int](#converting-to-int).

### Formatting and parsing

`formatDuration()` writes a duration like `Duration.String()` of Go, and `parseDuration()` reads it back
in the grammar of `time.ParseDuration()`: for logs, and for a timeout in an environment variable, a config
or an option of a command.

```php
use function Thesis\Time\{duration, formatDuration, parseDuration};

formatDuration(duration(hours: 1, minutes: 2, sec: 3.5)); // 1h2m3.5s
formatDuration(parseDuration('90s')); // 1m30s

parseDuration('1h2m3.5s');
parseDuration('250ms');
parseDuration('-1.5h');
parseDuration('0');
```

A string is numbers with a unit each (`h`, `m`, `s`, `ms`, `us` or `µs`, `ns`) after an optional sign, with a fraction
in any of them and no spaces. Only `0` has no unit. A number is a float converted like the function of its unit:
`parseDuration('1.5h')` is `hours(1.5)`. So a fraction of a nanosecond is rounded, while Go drops it,
and a number is as precise as a float, to 15 significant digits. A string that is not a duration
or is out of range throws [`Time\TimeException`](https://www.php.net/time-timeexception).

### Points in time

`durationBetween()` and `shiftTime()` count elapsed time between timestamps, so a change of the UTC offset (DST)
does not count. `shiftTime()` drops the nanoseconds below a microsecond, which
[`DateTimeImmutable`](https://www.php.net/DateTimeImmutable) cannot hold.

```php
use function Thesis\Time\{durationBetween, shiftTime};

$expiresAt = shiftTime($clock->now(), $ttl);
$retainedSince = shiftTime($clock->now(), $retention->negate());
$elapsed = durationBetween($startedAt, $clock->now());
```

`roundTimeTo()` rounds a time to a multiple of a unit since 1970-01-01 00:00:00 UTC: rounded down, the times
of one window give its start, a key for a limit or a metric.

```php
use function Thesis\Time\{minutes, roundTimeTo};

$now = new DateTimeImmutable('2026-01-01 12:34:56 Europe/Moscow');

roundTimeTo($now, minutes(5), RoundingMode::NegativeInfinity); // 2026-01-01 12:30:00 Europe/Moscow
```

The functions use multiples of elapsed time. With `hours(24)`, the multiples fall at UTC midnight,
whatever the time zone of the time, which is kept. The unit is positive and of whole microseconds,
anything else throws [`\ValueError`](https://www.php.net/ValueError).

`Time.Round()` and `Time.Truncate()` of Go do the same from the year 1: the results match for a unit
that divides a day, but a week starts on Thursday here and on Monday there.

The ends of int64 timestamps (the year ±292 billion) are out of reach: `shiftTime()` beyond them gives a wrong time
or an error, as [`DateTimeImmutable::add()`](https://www.php.net/datetimeimmutable.add) wraps around there, and
`roundTimeTo()` within 512 seconds of them
may give a time that is not a multiple of the unit.

## PSR-20 clocks

`WallClock` and `FrozenClock` implement
[`Psr\Clock\ClockInterface`](https://www.php-fig.org/psr/psr-20/#21-clockinterface).

```php
use Thesis\Time\{FrozenClock, WallClock};
use function Thesis\Time\sec;

$clock = new WallClock(); // the system time in the default time zone
$clock = new WallClock(new DateTimeZone('UTC'));

$clock = new FrozenClock(new DateTimeImmutable('2026-01-01 00:00:00 UTC')); // for tests
$clock->advance(sec(30));
$clock->now = new DateTimeImmutable('2027-01-01 00:00:00 UTC');
```

`FrozenClock` moves only when told: by `advance()` or by assigning `$clock->now`.

## Stopwatch

`Thesis\Time\Stopwatch` measures real elapsed time on the system's monotonic clock, even under virtual time.
Each reading is a [`Time\Duration`](https://www.php.net/time-duration).

Call `$watch->restart()` to measure again with the same stopwatch. Both the total time and the first lap
count from that call.

```php
$watch = Thesis\Time\Stopwatch::start();
$records = readRecords();
$readTime = $watch->lap();
writeRecords($records);
$writeTime = $watch->lap();
$total = $watch->elapsed();
```
