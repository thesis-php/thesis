<!-- #region title -->
# Thesis HTTP Client
<!-- #endregion title -->

<!-- #region description -->
Async HTTP/1.1 client with connection pooling and streamed bodies.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/http-client/php)](https://packagist.org/packages/thesis/http-client)
[![Release](https://img.shields.io/github/v/release/thesis-php/http-client)](https://github.com/thesis-php/http-client/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/http-client/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=http-client)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/http-client/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dhttp-client)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=http-client)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/http-client`](https://github.com/thesis-php/thesis/tree/main/packages/http-client).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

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
foreach ($response->body as $bytes) {
    $consume($bytes);
}
```

Each `Client\Middleware` receives the request and a `Client\Middleware\Pipeline`. The first layer is outermost.
Call `$pipeline->proceed($request->withHeader('Authorization', $value))` to forward a modified request,
or return a response directly. Each sequential call starts at the same next layer.
A request constructed with a string can be sent again. A streamed upload is owned by the client for one send,
including a cache hit. Middleware can call `tryReplay()` for a fresh attempt with the same metadata and payload.
It returns null for a single-use stream. A factory runs only when `takeBody()` claims the attempt.
Use `withBody()` to forward a copy with a different payload. Metadata copies share the original stream.
Each attempt allows one `takeBody()`, shared by its metadata copies. `closeBody()` discards an unclaimed body.

Derive a client for a service with `$client->withAppendedMiddleware($auth)` or
`$client->withPrependedMiddleware($tracing)`. Appended layers run after existing layers on the way to the transport.
Prepended layers run first. Both methods preserve argument order and share the original connection pool.

Final headers complete `send()`, including HTTP error statuses. The caller owns the response body.
Read through the message boundary to allow reuse. Closing an unfinished body releases the pool slot
and closes the socket. Reads may fail after `send()` returns. Chunked trailers are available at EOF.

Catch `Thesis\Io\IoException` around both `send()` and the body read to handle transport failures.
If sending fails or is cancelled, the server may already have received the request.
Middleware, a custom connector and a request body factory can propagate their own exceptions.

## Configuration

Pass TLS and pool or response limits in a `Client\Config`. Each new client creates its own pool, even with a shared
config. Use `withAppendedMiddleware()` or `withPrependedMiddleware()` to share a client's pool between services.

```php
use Thesis\Http\Client\Config;

$config = new Config(maxConnectionsPerOrigin: 4, maxIdleConnections: 0);
$client = new Client(config: $config, middleware: [$auth]);
```

## Reading responses

The read-only `$response->body` implements `Thesis\Http\Client\ResponseBody`.
The client provides the only implementation.
Copies of a response share the same body. Choose one way to read it, even when it is empty.
Starting any of these operations sets `$response->body->isClaimed` to `true` immediately for every copy.
A second attempt throws `LogicException`, even if the first is still running or failed.

- `$response->body->readBytes()` collects the decoded bytes.
- `$response->body->readJson()` decodes JSON into associative arrays by default. Pass `associative: false` for objects.
  Invalid JSON throws `JsonException`. Both collection methods accept `limit:` (8 MiB by default)
  and throw `OverflowException` on excess.
- Iterate over `$response->body` for chunks of up to 8192 decoded bytes. Use
  `$response->body->getIterator(chunkSize: 4096)` to change the maximum.
  Obtaining the iterator claims the body before iteration starts.
- `$response->body->drain()` reads to the end and discards the bytes, allowing connection reuse.
- `$response->body->takeReader()` transfers the decoded `BodyReader` to you. Read any prefix and the remaining bytes
  from that reader and close it when done.

After collection, draining or full iteration, call `$response->body->trailers()` for final fields.
Checking trailers does not claim the body. Pending trailers raise `LogicException`.
After `takeReader()`, use the reader’s `trailers()` method.
To abandon an unclaimed download without waiting, call `$response->body->close()`.
This also sets `isClaimed` to `true` and leaves an active reader or iterator open.

With ext-zlib the client advertises gzip and deflate. A matching response is decoded as it is read.
The returned headers describe the decoded body. Trailers are available at EOF.
An explicit `Accept-Encoding` leaves the bytes and headers under application control.
Range requests and partial responses retain their original representation.
Set `maxDecodedBytes` in `Client\Config` to bound decompression across streaming reads as well as collection.
Its default is `PHP_INT_MAX`. Invalid compressed data and excess decoded bytes raise `ContentCoding\DecodingFailed`.

## Redirects

Install `Client\Middleware\FollowRedirects` in the constructor to follow relative or absolute HTTP redirects.
By default a client returns the first response. The middleware follows at most ten transitions and returns the last
response with its body readable when the limit is reached.

```php
use Thesis\Http\Client\Middleware\FollowRedirects;

$client = new Client(middleware: [new FollowRedirects(limit: 5)]);
```

A 303 changes the method to GET except for HEAD. A 301 or 302 changes POST to GET.
Switching to GET discards the upload and its content headers. Other transitions, including 307 and 308,
preserve the method and body. Pass a factory as `body` to open a fresh reader whenever an attempt needs the upload,
including the first one. A string supplies this factory automatically. Passing a reader directly makes the upload
single-use. If a redirect requires resending it, the middleware returns the response with its body readable.

```php
use Thesis\Http\BodyReader;

$open = static fn(): BodyReader => new BodyReader\Chunks([
    'part one',
    'part two',
]);
$request = new Request('PUT', $uri, body: $open);
```

The next request drops application headers when the origin changes. Middleware inside `FollowRedirects`
runs again for each destination, so credential middleware must check the destination before adding credentials.
HTTPS-to-HTTP redirects, invalid locations and destinations containing user info return the redirect response.

## Cookie sessions

Install a `CookieJar` per login session. Put it after `FollowRedirects` so each redirect can set cookies
and the next request receives the cookies for its destination.

```php
use Thesis\Http\Client\Middleware\CookieJar;
use Thesis\Http\Client\Middleware\FollowRedirects;

$session = $client->withAppendedMiddleware(
    new FollowRedirects(),
    new CookieJar(),
);
```

The jar keeps cookies in memory and checks their domain, path, expiry and Secure flag. Domain cookies
are checked against the bundled [Public Suffix List](https://publicsuffix.org/).
An explicit `Cookie` header supplies all cookies for that request. The jar still accepts its response cookies.
A jar keeps up to 3000 cookies by default, evicting the oldest first. Pass `capacity` to change the limit.
The jar has no browser navigation context and does not apply SameSite rules.

## Deadlines

Wrap the entire exchange in a task deadline to cover waiting for a pool slot, connecting, uploading,
receiving headers and reading the response. A deadline around `send()` alone ends when the headers arrive.

```php
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

$data = timeout(sec(5), static fn() => $client->send($request)->body->readJson());
```
