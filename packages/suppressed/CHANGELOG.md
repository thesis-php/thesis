# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Attach additional failures to a `Throwable` with `Suppressed::add()` and read them with `Suppressed::all()`.
- Keep the first failure and attach each later failure to it with `Suppressed::combine()`.
