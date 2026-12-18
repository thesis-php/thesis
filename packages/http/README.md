<!-- #region title -->
# Thesis HTTP
<!-- #endregion title -->

<!-- #region description -->
Shared HTTP headers, cookies, streamed bodies and HTTP/1 framing.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/http/php)](https://packagist.org/packages/thesis/http)
[![Release](https://img.shields.io/github/v/release/thesis-php/http)](https://github.com/thesis-php/http/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/http/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=http)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/http/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dhttp)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=http)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/http`](https://github.com/thesis-php/thesis/tree/main/packages/http).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

## Installation

```sh
composer require thesis/http
```

For outgoing requests use [thesis/http-client](https://github.com/thesis-php/http-client).
For incoming requests use [thesis/http-server](https://github.com/thesis-php/http-server).

## Bodies

Read a `Thesis\Http\BodyReader` with `read($max)` until it returns null, then call `trailers()` for the final fields.
Close the reader to release its resources. Use `BodyReader\Bytes` for a string, `BodyReader\File` for a file,
and `BodyReader\Chunks` for an iterable of strings.

## Cookies

Construct `Cookies` from request headers. Read the first value with `$cookies->get('theme')` or every value in arrival order with
`$cookies->all('theme')`. Names are case-sensitive. A missing cookie returns null or an empty list.
Use `$cookies->has('theme')` to check whether the cookie is present, even if its value is empty.
Values retain their original encoding, including plus signs and percent escapes.

Defaults are `Path=/`, the current host, `Secure`, `HttpOnly` and `SameSite=Lax`. A cookie lasts for the
browser session unless you pass a `Time\Duration` as `maxAge`. Positive fractions round up to a whole
second. To expire a cookie, use the same path and domain you used to set it. For plain HTTP pass
`secure: false` when setting and expiring it. Pass `httpOnly: false` for access from JavaScript.
SetCookie accepts wire-format values. Encode application values containing spaces or other
unsupported bytes before passing them to the constructor.

## `Headers`

`Headers` is immutable. It treats names as case-insensitive and can store several lines under the same name.
If you accept either an array or a `Headers` object, call `Headers::from($headers)`.
It validates arrays through the constructor and returns an existing object unchanged.

```php
$headers = new Headers([
    'Accept' => ['text/html', 'application/json;q=0.9'],
    'User-Agent' => 'thesis',
]);

$headers->has('accept');          // true
$headers->get('ACCEPT');          // 'text/html, application/json;q=0.9'
$headers->all('accept');          // ['text/html', 'application/json;q=0.9']
$headers->get('cookie');          // null

$headers = $headers
    ->with('accept', 'text/plain')           // replaces the lines of the field
    ->withAdded('set-cookie', 'a=1')         // adds a line
    ->withAddedHeaders(['Set-Cookie' => 'b=2'])
    ->without('user-agent');

foreach ($headers as $name => $lines) {
    // 'accept' => ['text/plain'], 'set-cookie' => ['a=1', 'b=2']
}
```

- `withVary('Origin', 'Accept-Encoding')` adds missing names across all Vary lines, ignoring case.
  A wildcard covers every field.
- Names are stored in lowercase, as HTTP/2 requires.
- `get()` joins the lines of a field with a comma, as RFC 9110 defines. `set-cookie` is the exception:
  its lines cannot be joined, use `all()`.
- `Headers` throws `\ValueError` if a name is invalid or a value contains a forbidden control character.
  So user input with `\r\n` in it cannot add a line to a message (response splitting). Spaces and tabs
  around a value are trimmed.
