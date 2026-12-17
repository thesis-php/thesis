# PHP code

Read this file in full for PHP work in packages and tools. It omits rules enforced by `make fixer`
and `make rector`. See [tests](tests.md) for test rules.

## Form

- Omit `<?php` from PHP examples in documentation.
- Use syntax and APIs supported by the lowest PHP in the manifest. Record the version and reason in
  the package's `AGENTS.md`. PHP 8.6 allows defaults on `readonly` properties, `Time\Duration` and `clamp()`.
  Until all analyzers parse partial function application (PFA), use it only in documentation examples.
  For the same reason, Rector applies sets through 8.5.
- Limit lines to 120 characters, including comments and tests. Only an unbreakable string literal
  (an exception message or expected error) or URL may exceed this.
- Keep inline annotations on one line (`/** @var list<int> $ids */`).
- Keep a call on one line if it fits, even with named arguments (`self::bytes($random, min: 0, max: 40)`).
  Otherwise use one argument per line with a trailing comma. Name every argument so names line up.
  Exclude arguments to a variadic parameter (`\sprintf()`, `...$args`). Naming them would change the keys.
- Name arguments when they clarify flags and literals (`strict: true`, `limit: 3`), neighbours easy to swap
  (`actual:` and `expected:`), calls to our own code with many parameters, data objects built field by field
  (DTOs and manifests) and rarely used functions (`proc_open()`, `stream_socket_pair()`).
  Skip names when the call already reads well, as in `substr($bytes, $offset, $length)`.

### Numbers and constants

- Group magnitudes by hand. The fixer grouped even years (`2_026`). Use thousands for decimal integers
  of five or more digits (`10_000`, `65_536`, `1_048_576`) and bytes for hex literals over four digits
  (`0x7F_FF_FF_FF`, `0x01_02_03_04`). Leave shorter ones intact (`1000`, `3600`, `8192`, `0xFFFF`, `0x8000`).
  Never group fractions or identifiers such as years, ports (`$port <= 65535`) and protocol codes.
- Write derived numbers as computations. PHP folds `1024 * 1024`, `24 * 60 * 60` seconds,
  `250 * 1_000_000` nanoseconds, `60 * SECONDS_PER_MINUTE` and `2.0 ** 63` at compile time.
  Use hex for binary type bounds (`0xFFFF`, `0xFF_FF_FF_FF`, `-0x80_00_00_00`).
  Use literals for counts (`10_000` messages), protocol limits or codes (`65_535` bytes per datagram,
  `PIPE_BUF` 4096, a port) and irreducible bounds (`MAX_SECONDS` of `Time\Duration`).
- Use `UPPER_SNAKE_CASE` for constants. Public DSL directives may use `camelCase` (`doNotAutowire`).
  Use `ClassCase` for enum cases and aliases (`Order::Network` aliases `Order::Big`).
- Name a number with a constant when it repeats with one meaning (`SECONDS_PER_HOUR`) or lacks context.
  Keep literals where the line explains them, as in a named default (`$heartbeat ?? sec(60)`), a variable
  (`$defaultPort = ... 5672`), a field (generated `BasicProperties` flags), a protocol table (`Methods`) or a test.

### Expressions

- Use `|>` for several transformations of one value to replace deep nesting or a chain of temporaries.
  Keep one or two calls nested (`f(g($x))`).
- In a `match` over a closed set (enum, union, `@phpstan-sealed` interface), name every member explicitly,
  including the last (`$event instanceof Ended`). Omit `default` so PHPStan reports `match.unhandled` on a new member.
  Use `default` for an open set such as protocol codes, strings, open interface implementations or `mixed`.
- Omit return types on closures and arrow functions (`static fn() => new X()`). Add one only when PHPStan
  cannot infer the type through a generic parameter, as with nested `callable(): T` and `ScopedValue::with()`
  inside `async()` in thesis/async tests.
- Use `dirname(__DIR__)` or `dirname(__DIR__, 2)` for parent directories. Paths without `..` read better
  in errors and compare as strings.
- Prefer the target PHP's language features and standard library to older equivalents and userland packages.
  Use first-class callables (`f(...)`) over wrapper closures, variadics (`...$args`) over `func_get_args()`
  and `Uri\WhatWg\Url` over `parse_url()` or a URL library.
- Change a byte with `substr_replace()`. The fixer's `long_to_shorthand_operator` rewrites
  `$s[$i] = $s[$i] ^ $mask` to `^=`, which fails on a string offset. Remove this rule once the fixer
  leaves offsets alone (PHP-CS-Fixer/PHP-CS-Fixer#9760).

## Reading

- If readers must rearrange an inequality, trace a bit trick or recount a bound, use a plainer expression,
  a named variable or a function, even if it takes an extra line. Keep a trick only with benchmark evidence
  (the hot path of `Buffer`) and a comment on that line saying what it computes.
- Explain non-obvious reasons, constraints and traps. If a comment retells the code, rename the variable,
  method or class and delete the comment. Keep PHPDoc types.
- Write comments, errors and docs in plain English that readers understand at once. PHPDoc may start with
  a verb (`Waits for a free permit.`). A short note may be a phrase (`Requires PHP 8.6+.`).
  Replace stand-ins (`one`, `that of`, `the change`) with names. Put conditions first (`When X, ...`).
  Prefer `the package's suite` to `the suite of the package`. Split long sentences and cut empty words.
- Name the actor or object when ambiguous. For I/O, name the stream whose `close()` ran or the peer
  that closed its end of the connection.
- In `@param` and `@return` name the value and explain special cases (`the peer's certificate, or null
  if the peer sent none`). Put longer explanations above the tags.
- Reserve one-letter names for loop indices (`$i`) and comparator operands (`$a`, `$b`).
  Names like `$n`, `$o` and `$v` make readers look up what they hold.
- Follow standard library names. Use `$length` for a byte count (`substr()`, `fread()`), `$offset` for a
  position and `$bytes` for data. In write loops `$sent` counts bytes from one call and `$written` the total.

See [API contracts](php-api.md) for declarations, [objects](php-objects.md) for class design and shared
state, [exceptions](exceptions.md) for failure contracts, cancellation, callbacks and PHPStan checks,
and [warnings](errors.md) for PHP functions that warn on failure.

## Decisions

- Rejected: naming arguments mechanically, such as in every call with more than two. This adds noise
  around the standard library.
- Rejected: PHPStan's `reportAlwaysTrueInLastCondition: true` from the scaffold. It flagged the last
  exhaustive `match` arm as always true, forcing a `default` that hid new members. With it off, PHPStan
  still reports missing members and always true arms before the last.
- Rejected: Rector or PHP CS Fixer rules for named arguments in multiline calls and static constructor order.
  Both are fragile and costly to write and maintain. Method parameters need reflection and returning `self`
  does not always mean a static constructor. Reviews catch these cases.
