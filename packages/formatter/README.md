<!-- #region title -->
# Thesis Formatter
<!-- #endregion title -->

<!-- #region description -->
Formats PHP values and names for error messages.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/formatter/php)](https://packagist.org/packages/thesis/formatter)
[![Release](https://img.shields.io/github/v/release/thesis-php/formatter)](https://github.com/thesis-php/formatter/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/formatter/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=formatter)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/formatter/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dformatter)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=formatter)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/formatter/)

> This read-only repository mirrors
> [`packages/formatter`](https://github.com/thesis-php/thesis/tree/main/packages/formatter).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Format PHP values, classes, functions and parameters as short strings for error messages.

```php
use function Thesis\Formatter\formatValue;
use function Thesis\Formatter\formatParameter;

throw new \ValueError(\sprintf(
    '%s must be positive, got %s.',
    formatParameter($fn, 'limit'),
    formatValue($limit),
));
// Thesis\Example\Client::fetch($limit) must be positive, got -1.
```

## Installation

```shell
composer require thesis/formatter
```

## Values

`formatValue(mixed $value): string` formats a value using PHPStan type notation.

```php
formatValue(null);                    // null
formatValue(42);                      // 42
formatValue(1.0);                     // 1.0, apart from an int
formatValue("it's");                  // 'it\'s'
formatValue("line\n");                // "line\n"
formatValue("Приве\xD1");             // "Приве\xD1"
formatValue("abc\u{202E}");           // "abc\u{202E}"
formatValue([]);                      // array{}
formatValue([1, 2]);                  // list{1, 2}
formatValue(['id' => 1, 'a b' => 2]); // array{id: 1, 'a b': 2}
formatValue((object) ['x' => 1]);     // object{x: 1}
formatValue(Suit::Hearts);            // App\Suit::Hearts
formatValue(new Service());           // App\Service
formatValue(new class {});            // class@/app/src/foo.php:12
formatValue(static fn() => null);     // function@/app/src/foo.php:12()
formatValue($stream);                 // resource (stream)
```

Strings use single quotes for ordinary text. When a string contains invalid UTF-8 bytes, control characters,
formatting characters or separators other than a plain space, it uses double quotes and escapes those characters.
The surrounding text stays readable.

Arrays and objects share a 500-byte budget with their contents. Punctuation, the last item and class or closure names
can take the result past that budget.

- Strings show up to 100 characters within the remaining budget. A trailing `...` marks a cut after the closing quote.
- Arrays and objects show up to three levels of contents. An ellipsis marks omitted items, as in `list{1, 2, 3, ...}`.
  The depth limit also stops cycles.

Float precision follows [`var_export()`](https://www.php.net/var_export) and the `serialize_precision` setting.
Only [`stdClass`](https://www.php.net/stdclass) itself shows its properties. Its subclasses show their class name.

## Code

```php
formatClass(Service::class);                 // App\Service
formatClass(new class extends Base {});      // App\Base@/app/src/foo.php:12
formatFunction('strlen');                    // strlen()
formatFunction([Service::class, 'create']);  // App\Service::create()
formatFunction($service->handle(...));       // App\Service::handle()
formatFunction(new Invokable());             // App\Invokable()
formatFunction(static fn() => null);         // function@/app/src/foo.php:12()
formatParameter([$service, 'handle'], 'id'); // App\Service::handle($id)
formatProperty(Service::class, 'count');     // App\Service::$count
formatCallSite($site);                       // App\Service::handle() at /app/run.php:8
```

For declarations inside [`eval()`](https://www.php.net/eval), the location points to the outermost `eval()` call.

Nothing is loaded or reflected to format a name: an error may be about a class or a function
that does not exist, or a name of an anonymous class from another process. A string that is not a name
of PHP is formatted as a string literal (`formatClass("a\nb")` is `"a\nb"`), and what is not a callable
as a value (`formatFunction(42)` is `42()`), so the functions never fail.

For reflection objects, use `formatReflectedClass()`, `formatReflectedFunction()` (a function, a method or a closure),
`formatReflectedParameter()` and `formatReflectedProperty()`. Cast a reflected type to a string with `(string) $type`.
