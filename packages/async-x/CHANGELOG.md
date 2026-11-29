# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Start child tasks with `task()` or `Group::task()`, await their results and suspend them with `delay()`.
  Waiting from {main} also advances timers and stream I/O.
- Read additional unhandled task failures with `suppressed()`.
- Cancel a task and its descendants with `Task::cancel()`. Delays, waits and attempts to start children of a cancelled task observe the request.
- Protect waits during asynchronous cleanup with `shield()`.
- Start owned background tasks with `daemon()` and `Group::daemon()`.
- Yield until the next batch of ready work with `checkpoint()` and bound an operation and its descendants with `timeout()`.
