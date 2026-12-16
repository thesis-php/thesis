# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `SharedMemory` stores strings with optional TTLs in a fixed amount of shared memory.
- `SharedMemory::recover()` lets the owner finish creating a cache after a crash.
- `SharedMemory::take()` atomically reads and removes a stored value across processes.
- `getOrCompute()` coordinates concurrent misses across processes and respects writes during a load.
