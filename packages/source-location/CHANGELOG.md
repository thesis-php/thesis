# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0] - 2026-12-09

### Added

- Capture the immediate call with `CallSite::immediate()` or read an existing stack frame with `CallSite::fromFrame()`.
- Find class declarations with `Location::ofClass()`.

### Changed

- **BC break:** Replace `caller($skip)` with `CallSite::outside($directories)`. Read the called function and class
  from `CallSite::$function` and `CallSite::$class` in place of `Caller::$callee`.
- **BC break:** Construct a location with `Location::of($file, $line)` in place of `new Location($file, $line)`.
- Dropped the dependency on `composer-runtime-api`.

### Removed

- **BC break:** Replace `new Caller($location, $callee)` with `new CallSite($location, $function, $class)`.
  Pass `null` for a free function.
- **BC break:** To replace `(string) $caller`, install `thesis/formatter ^0.2.2` and call `Thesis\Formatter\formatCallSite($site)`.
- **BC break:** Removed `Location::$shortFile`. Use `$location->file` and shorten it relative to your own base directory.

### Fixed

- `CallSite::outside()` recognizes relative paths and symlinks to excluded directories.
- Preserve directory names containing PHP's `eval()` marker when resolving source locations.

## [0.1.1] - 2026-11-23

### Changed

- The package now requires PHP 8.4+ instead of 64-bit PHP 8.5+.

## [0.1.0] - 2026-11-17

### Added

- `Location` of a file and a line: the code of `eval()` resolved to the outermost `eval()`, a short path.
- `caller()`: the first call of the stack written outside a library, where it is and what it calls.
