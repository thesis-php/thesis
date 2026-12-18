# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- The `Thesis\Cache` interface uses `Time\Duration` for TTLs.
- `Cache::getOrCompute()` loads missing values with a fixed TTL or a TTL derived from the computed value.
- `Cache\Prefixed` prefixes cache keys. `Cache\None` never stores values.
- `Cache\Serialized` uses two callbacks to store and restore values in a `Cache<string>`.
  `Cache\Serialized::php()` uses native PHP serialization.
