## Why

Many functions of PHP fail with a warning and `false`. `exceptionally()` throws the warning
as an [`\ErrorException`](https://php.net/manual/class.errorexception.php) with its message, level
(`getSeverity()`), file and line.

`false` is a failure too, so the result type has no `false`: `string` above, `true` for `bool`. When the function
returns `false` and no error was thrown (at another level, swallowed by another handler or none),
`exceptionally()` throws an `\ErrorException` of `E_WARNING`.

So `false` as an answer throws too: `fgets()` and `readdir()` at the end, `flock()` with `LOCK_NB`,
`unserialize()` and `json_decode()` of a `false`. Return something else instead:

```php
$line = exceptionally(static function () use ($handle) {
    $line = fgets($handle);

    return $line === false ? null : $line; // null at the end, a warning is still thrown
});
```

A generator function returns its generator before its body runs: call `exceptionally()` inside the body.

## Levels

By default every level except `E_DEPRECATED` and `E_USER_DEPRECATED` is thrown: deprecations usually come
from other libraries and should not stop the code. The second argument sets the levels:

```php
exceptionally($fn, E_USER_WARNING | E_USER_NOTICE);
exceptionally($fn, E_ALL); // deprecations too
```

An error at another level goes to the previous error handler, but a `false` after it is thrown.
In nested calls the innermost function chooses the levels and whether to throw suppressed errors.

## Suppressed errors

Both functions accept the same levels and throw when the callable returns `false`.
`exceptionally()` throws errors at the selected levels even when suppressed.
With `exceptionallyIfReported()`, an error suppressed by `@` or `error_reporting()` goes to the previous handler. The `false` after it is still thrown:

```php
use function Thesis\exceptionallyIfReported;

exceptionallyIfReported(static fn() => @file_get_contents('/path/to/file')); // throws: returned false and no error was thrown
```

As in PHP, `@` does not suppress `E_USER_ERROR` and `E_RECOVERABLE_ERROR`.

## Fibers

Use either function around the synchronous operation that can warn. Do any async waits outside the call.
PHP shares one error handler stack across fibers. Suspending the current fiber or starting or resuming another
fiber inside the callable exposes that fiber to the temporary handler.

## Other error handlers

The callable may install a handler of its own. Restore it in `finally` before the callable returns or throws.
Leave handlers installed before the call in place. On exit, `exceptionally()` pops the top handler.
If the callable leaves its handler on top, PHP pops that handler and leaves the temporary one installed.

`exit()` and fatal errors skip cleanup. The temporary handler can still receive errors during shutdown.
