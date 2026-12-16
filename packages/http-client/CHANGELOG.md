# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Keep an in-memory cookie session with `Client\Middleware\CookieJar`.
- Send HTTP requests with `Client`, constructor middleware, pooled connections and streamed uploads and responses, including early responses during uploads.
- Replace a request payload with `Request::withBody()` or release an unclaimed stream with `Request::closeBody()`.
- Replace all values of one request header with a string or list of strings using `Request::withHeader()`.
- Derive clients sharing a pool with `withAppendedMiddleware()` and `withPrependedMiddleware()`.
- Read or iterate over `$response->body` (`Client\ResponseBody`) once. Check `isClaimed` to see if it is available.
  Use `readBytes()` or `readJson()` to collect it, `trailers()` for final fields or `takeReader()` for direct access.
- Discard a response with `$response->body->drain()` for reuse or `$response->body->close()` to stop without waiting.
- Negotiate gzip and deflate responses with ext-zlib and decode them while streaming.
- Follow HTTP redirects with explicit `Client\Middleware\FollowRedirects` middleware.
  Pass a factory as the request body and use `Request::tryReplay()` to create an independent attempt.
- Configure TLS, pool capacity and response limits with `Client\Config`.
