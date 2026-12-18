# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Extend `Reader\Exclusive` to reject overlapping reads in a custom reader.

- The package provides a byte buffer with typed encoding, non-blocking streams and standard I/O.
- If `stdin()`, `stdout()` or `stderr()` cannot open the stream, the `RuntimeException` includes the cause when available.
- `Stream` takes an open stream resource and throws `TypeError` for other arguments.
- Stream waits and cancellation use `thesis/async`. Concurrent writes to a `Stream` run in call order.
- `Reader\Bytes` reads bytes from a string in memory and exposes its total size.
- `Reader::read()` returns `null` at EOF and throws `ConcurrentRead` if a read is already in progress on the same reader.
