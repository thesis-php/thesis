# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.5.0] - 2026-12-09

### Added

- `Thesis\exceptionallyIfReported()`: throws `\ErrorException` for selected levels enabled by `error_reporting()`.

### Changed

- **BC break:** `exceptionally()` throws errors at the selected levels even when suppressed.
  Use `exceptionallyIfReported()` to respect suppression by `@` or `error_reporting()`.
- **BC break:** Wrap only synchronous operations in `exceptionally()`. Keep fiber switches outside the callable
  and restore any handlers it installs before it returns or throws.
- Lowered the minimum PHP version from 8.2.2 to 8.2.0 and removed the dependency on `symfony/polyfill-php85`.

## [0.4.1] - 2026-12-03

### Changed

- The package now requires PHP 8.2.2+ instead of 64-bit PHP 8.5+.

## [0.4.0] - 2026-11-17

The package moved to the [Thesis monorepo](https://github.com/thesis-php/thesis).

### Changed

- **BC break:** Requires 64-bit PHP 8.5+.
- **BC break:** The parameters of `exceptionally()` are renamed: `$function` to `$fn`, `$errorLevels` to `$levels`.
- **BC break:** `exceptionally()` throws an `\ErrorException` when the callable returns `false` without an error.
- Levels turned off by `error_reporting` are not thrown.
- The callable may suspend a fiber: errors of other fibers are not thrown meanwhile.

### Fixed

- An error that is not thrown goes to the previous error handler instead of bypassing it.
- A handler that other code sets while the callable runs is no longer taken off.

## [0.3.0] - 2026-03-30

### Changed

- **BC break:** `E_DEPRECATED` and `E_USER_DEPRECATED` are no longer converted by default. Pass `E_ALL` explicitly to include them.
- **BC break:** Errors suppressed with `@` are no longer converted to exceptions.
