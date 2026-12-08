# thesis/formatter

This package formats values and code for error messages.

## Invariants that must not be broken

- The package runs on PHP 8.4+, the rest of the monorepo on 8.6. The code, tests included, has no syntax or API
  newer than 8.4. PHPStan and Rector take the PHP of the monorepo and miss it, `make test-alone P=formatter`
  on 8.4 and 8.5 catches it. A rule of the 8.5 set of Rector that rewrites the code gets a `RectorSkip`
  in the manifest.
- `make test-alone` installs thesis/source-location from Packagist, not from the monorepo: a change that needs
  an unreleased one fails there until thesis/source-location is released. Raise its lower bound in the manifest then.
- Formatting never fails and never grows without a bound: it runs while an error is reported, often on a value
  from outside. Every function takes any input of its native type and formats what it does not recognize
  as a value or a string literal (`formatFunction(42)` is `42()`), never asserts on it.
- `formatValue()` has one budget of `MAX_LENGTH` for the whole output: each part of `ValueFormatter` gets
  what is left of it before the part (`$maxLength`) and returns its string, items stop once it is used up,
  and a string or a key gets only what is left of it, so the output goes past `MAX_LENGTH` by the punctuation
  around the last item (515 bytes in the tests) and by a name of a class or a closure, which do not come from
  outside. Nesting stops at `MAX_DEPTH`, which also ends cycles of objects and references.
- A string is a valid PHP literal of the same bytes (`FormatFuzzTest` evaluates it back) and shows nothing
  that is invisible or looks like something else: `StringFormatter` splits it into well-formed UTF-8 characters
  and single bytes, and escapes the bytes, `\p{Cc}`, `\p{Cf}` and `\p{Z}` but U+0020. Validity is judged
  per character, not for the whole string: one bad byte after the cut, or a character cut by `substr()` upstream,
  does not turn readable text into hex. Only the shown part is split, never the whole string.
- Single-quoted while nothing is escaped, and then a backslash is escaped only where PHP reads it as an escape
  (before `'`, `\` or the end): class names in strings stay readable (`'Foo\Bar'`).
- Nothing is loaded or reflected to format a name: an anonymous class is parsed from its name
  (`<parent>@anonymous\0<file>:<line>$<n>`), since the name may come from another process where it is not declared
  (reflecting it threw), and `formatFunction()` takes `mixed`, since the native `callable` autoloads the class
  of `'Foo::bar'`. A string that is not a name of PHP (`Internal\name()`) is a string literal, so a name from outside
  cannot inject a newline into a message.
- A call site formats named functions and methods with `formatFunction()`, including the declaration location
  of an anonymous class. A closure uses its stack name, which already includes its declaring class. Strip the
  anonymous class's NUL suffix inside that name. The path can contain a newline or another suffix. If PCRE fails,
  cut at the first NUL.
- A location (of a closure, of an anonymous class) is `Thesis\SourceLocation\Location`, written with its full path:
  the code of `eval()` is resolved there. A name of an anonymous class with the line 0 is not one of PHP.
- The parameter of a closure declared in a method reflects its function as a `\ReflectionMethod` named
  `{closure:...}`: `reflectedFunctionName()` checks for a closure before a method.

## Decisions

- Rejected: PHP 8.2, like thesis/time. thesis/source-location requires 8.4 (its `AGENTS.md`), and before 8.4
  a closure is named `App\{closure}`, which `reflectedFunctionName()` does not take for a closure (checked on 8.2
  and 8.3). The constants with types would also lose them (8.3).
- Continues the older `thesis/formatter` (0.1.0) in the monorepo, the next series is 0.2.
- Values are written in the notation of PHPStan (`list{1, 2}`, `array{a: 1}`, `array{}` for an empty array,
  `...` for the rest) because readers of the errors know it. Exceptions where PHPStan has no notation:
  `object{...}` for `\stdClass`, a double-quoted literal, `'...'...` for a cut string (the dots outside
  the quotes, since inside they would look like content), `resource (closed)` of `get_debug_type()`.
- Only `\stdClass` itself shows its properties (`$value::class === \stdClass::class`), any other object, a subclass
  of `\stdClass` included, is its class only: its properties may hold secrets and are rarely what the error is about.
- A float is `var_export()`, so its digits follow the `serialize_precision` ini setting (exact by default):
  PHP has no formatting of a float independent of ini, and writing one is not worth it.
- An escaped character is `\u{...}`, decoded from its bytes without mbstring or intl: the package needs
  no extension. Escaping `\p{Cf}` breaks an emoji sequence joined by U+200D into its parts: accepted,
  a zero-width character in an error message is more often a trap than an emoji.
- A string is measured for the budget by its escaped length, a quote, a backslash and a dollar count as two
  bytes: the quoting is chosen after the cut, and one of the two quotings escapes them.
- `ValueFormatter` is static: the only state of the old object-function was its output buffer, which told
  how much of the budget was used, and the budget left is passed down as an `int` instead.
- The limits are constants, not parameters: nobody has needed another one. A parameter would also promise
  an exact bound, which `MAX_LENGTH` is not.
- `formatClass()` and `formatProperty()` take any string and `formatFunction()` any callable, string or pair
  in PHPDoc: an error is often about a class or a method that does not exist, a caller must not need
  `@phpstan-ignore` for it.
- Rejected: `formatReflectedType()` of the older package, `(string) $type` does the same and puts the parentheses
  of a DNF type (`(A&B)|C`), which it lost. Rejected: a parameter by position (`f($0)`), nobody used it.
- `formatValue()`, not `format()` of the older package: a bare `format` reads like a format string
  (`sprintf()`, `DateTime::format()`), and all the functions are `format<What>()`.
- The functions are in `Thesis\Formatter\`, unlike `Thesis\exceptionally()`: nine peer functions with common
  verbs are not one entry point named after the package, they do not take names in the root of the ecosystem.
