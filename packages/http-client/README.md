<!-- #region title -->
# Thesis HTTP Client
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/http-client/php)](https://packagist.org/packages/thesis/http-client)
[![Release](https://img.shields.io/github/v/release/thesis-php/http-client)](https://github.com/thesis-php/http-client/releases)
[![License](https://img.shields.io/packagist/l/thesis/http-client)](https://github.com/thesis-php/http-client/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=http-client)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/http-client/src)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/http-client`](https://github.com/thesis-php/thesis/tree/main/packages/http-client).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Asynchronous HTTP/1.1 client with connection pooling and streamed request and response bodies.

## Installation

```sh
composer require thesis/http-client
```

See the shared [headers](https://github.com/thesis-php/http#headers) and [body readers](https://github.com/thesis-php/http#bodies).

## Client

Reuse a `Thesis\Http\Client` across requests to share its HTTP/1.1 connection pool.

```php
use Thesis\Http\Client;
use Thesis\Http\Client\Request;

$client = new Client(middleware: [$auth]);
$response = $client->send(new Request('GET', 'https://example.org/feed'));
try {
    while (($bytes = $response->body->read(8192)) !== null) {
        $consume($bytes);
    }
} finally {
    $response->body->close();
}
```

Each `Client\Middleware` receives the request and a `Client\Middleware\Pipeline`. The first layer is outermost.
Call `$pipeline->proceed($request->withHeader('Authorization', $value))` to forward a modified request,
or return a response directly. Each sequential call starts at the same next layer.
Strings can be sent again. A streamed upload is owned by the client for one send, including a cache hit.

Derive a client for a service with `$client->withAppendedMiddleware($auth)` or
`$client->withPrependedMiddleware($tracing)`. Appended layers run after existing layers on the way to the transport.
Prepended layers run first. Both methods preserve argument order and share the original connection pool.

Final headers complete `send()`, including HTTP error statuses. The caller owns the response body.
Read through the message boundary to allow reuse. Closing an unfinished body releases the pool slot
and closes the socket. Reads may fail after `send()` returns. Chunked trailers are available at EOF.
