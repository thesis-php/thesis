# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Install `thesis/http-server` for the server and `thesis/http-client` for the client.
  Shared HTTP types and framing stay in `thesis/http`.

### Added

- `Headers::from()` builds headers from an array or returns the existing `Headers` object unchanged.
- Append field lines from an array or another header collection with `Headers::withAddedHeaders()`.
- Implement streaming bodies with `Thesis\Http\BodyReader`, or use `BodyReader\Bytes`, `BodyReader\File`
  and `BodyReader\Chunks`.
- Add `Headers::withVary()` to merge field names when composing middleware.
- Append field lines with `Response::withAddedHeaders()`.
- Share immutable headers, HTTP methods and status codes across roles. Import the PHPStan type `StatusCode` from `Status`.

### Removed

- Remove the shared `Message` class.
