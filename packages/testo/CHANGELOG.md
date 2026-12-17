# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `#[VirtualTime]` runs tests and hooks on the loop’s virtual clock.
- `#[RandomizeSchedule]` shuffles ready work on either clock.
  A failed randomized test prints its `THESIS_SEED` for replay.
