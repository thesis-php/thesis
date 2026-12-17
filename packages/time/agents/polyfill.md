# The `Time\Duration` polyfill

## Native behavior and namespaces

- Match the C class down to exception classes, messages and previous exceptions. When the implementations
  differ, check `ext/date/time_duration.c` and timelib's `lib/duration.c` and `lib/parse_iso_intervals.re`
  in php-src. The C code decides.
- The `Time\` namespace belongs to PHP. Keep only `Time\Duration`, `Time\TimeException` and their loader
  `load.php` in `polyfill/`. Keep other code such as `IsoInterval` in `Thesis\Time\Internal`.
- Keep `$signedSeconds` and `$signedNanoseconds` as the first properties. Their docblock explains how
  `<`, `==`, `<=>`, `min()`, `max()` and `sort()` depend on this order. `__serialize()` leaves them out.
- Write `Time\Duration` literally in messages. Using `self::class` would expose the renamed copy in `DurationFuzzTest`.
- The manifest excludes `Time\TimeException` from PHP CS Fixer so it remains open to subclasses, as in PHP 8.6.

## Loading and PHPStan

- Load the polyfill eagerly in `polyfill/load.php` behind `class_exists()`.
  Rejected: a `classmap` of `polyfill/` as for the stubs of `symfony/polyfill-*`. PHP 8.6 never reaches it at
  runtime, but a user's PHPStan on 8.6 would find `Time\Duration` there and use the polyfill's private constructor
  and methods for the built-in class, even behind `if (\PHP_VERSION_ID < 80600)`. A PSR-4 entry for `Time\`
  would also claim a PHP namespace.

## ISO 8601 and serialization

- Replicate timelib's scanner for ISO 8601. `\DateInterval` drops the start, end and recurrences.
  The native class rejects each with its own message.
- Match PHP 8.6 for data `serialize()` writes, wrong types and values, missing keys and extra keys.
  Rejected: matching the C class on data `serialize()` never writes. PHP 8.6 accepts mangled keys, rejects
  a reference between values and treats `__unserialize([])` on a live duration as a no-op.
  Matching these cases would require the unmangling, scopes and references of `object_properties_load()`
  for input nobody makes.

## Differences from PHP 8.6

Rejected: matching the C class where a userland class cannot. Keep these differences in the
[README](../README.md#duration-polyfill).

- Passing `null` for an int in coercive mode throws `TypeError`. PHP 8.6 deprecates it and takes 0.
  A `?int` would also accept `null` in strict mode and a method cannot tell which mode the caller uses.
- `var_dump()` and an `(array)` cast show `$signedSeconds` and `$signedNanoseconds`, which comparison needs.
  Reflection sees `__serialize()`, which keeps them out of `serialize()`.
- Extra arguments are ignored. Matching PHP 8.6's `ArgumentCountError` would require `func_num_args()` in
  every method for calls that already fail on 8.6 and in PHPStan.

## Comparing the polyfill with the native class

- `DurationTest` checks values from PHP 8.6 against both implementations. Run `make test P=time` for 8.6
  and `PHP_VERSION=8.2 make test-alone P=time` for the polyfill. CI checks 8.2 to 8.5.
  `outcome()` includes the messages of previous exceptions.
- Mutation testing runs on 8.6 without the polyfill. `IsoInterval` lives in `src/` and has direct tests.
- `DurationFuzzTest` runs only on 8.6. It compares a renamed polyfill copy (`loadPolyfillCopy()`) with the
  native class on random inputs, including ISO strings built from the grammar and then broken.
  Put boundaries random inputs miss, such as a product of exactly 2^64 - 1, in `DurationTest`.
