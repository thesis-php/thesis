# thesis/exceptionally

`exceptionally()` throws the PHP errors of a callable as `\ErrorException`. The quick start is in `README.md` and the API details are in `docs/reference.md`.

## Rules

- Wrap synchronous operations only. PHP shares its error handler stack across fibers. The callable stays in
  its fiber and balances its handler stack, so each call installs one handler and restores it in `finally`.
- The innermost call chooses the levels. A nested handler skips the enclosing package handler when forwarding
  an error so the outer levels cannot turn it into an exception. `exceptionally()` throws selected levels even under suppression.
  `exceptionallyIfReported()` forwards suppressed errors to the previous application handler. Returning false directly would bypass that handler.
- The previous handler gets every forwarded level because PHP does not expose its level mask.
- Code and tests support PHP 8.2, the oldest version supported by Testo.

## Decisions

- The function is `Thesis\exceptionally()`, as in the old `thesis/exceptionally`: `Thesis\Exceptionally\...`
  stutters. Keep its companion `Thesis\exceptionallyIfReported()` alongside it.
  The manifest sets `rootEntry: true`, the handler and the helpers of the tests are
  in `Thesis\Exceptionally\`.
- `false` is a failure, checked after the call: it comes back without an error when the error was suppressed,
  at another level, swallowed by another handler, or there was none (`curl_exec()`, `preg_match()`).
  The return type `(T is false ? never : T)` of `callable(): T` is distributed by PHPStan over a union
  (`bool` to `true`, `string|bool` to `string|true`), `callable(): (T|false)` returning `T` is not
  (`types/ExceptionallyTypes.php`). The exception has `E_WARNING`: it stands for the warning.
  Accepted: `false` as an answer throws too (`fgets()` at the end), the caller returns something else (`docs/reference.md`).
  Rejected: no check (the caller repeats `=== false` and forgets it); narrowing by the PHPStan extension
  for a list of functions (suppression, levels and handlers decide at runtime); a second function with the check,
  or wrappers per function like `thecodingmachine/safe` (one more choice for no gain); rethrowing the last
  error that was not thrown (a record per error, and a guess: an unrelated notice would pass for the reason).
- Rejected: `exceptional()`, a wrapper that makes a callable exceptional: `static fn() => exceptionally(...)`
  is just as short, and the old `exceptional()` was broken.

## Tests

- `types/ExceptionallyTypes.php` holds `assertType()` fixtures, never executed: `make phpstan` checks them.
- A deprecation is triggered by `deprecate()` of `tests/Exceptionally/helpers.php`, never by `trigger_error()`
  in a test: the `error_suppression` rule of PHP CS Fixer puts `@` before it. Test suppression separately from level selection. The manifest excludes the file from the fixer.
- Testo creates one instance of a test class for all its tests: `#[BeforeTest]` resets `$passedOn`.
