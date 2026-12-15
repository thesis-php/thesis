# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `Cache\Local` evicts the least recently used entries and expires entries lazily.
- Concurrent misses and writes take turns per key. Different keys can load concurrently.
- `Cache\Local::take()` waits for a pending load on the key and atomically reads and removes the entry.
- `Cache\Local` implements `Countable` and counts only unexpired entries.
