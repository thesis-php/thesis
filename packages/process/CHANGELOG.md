# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Start a Unix worker with `Thesis\Process::start()` in a `Thesis\Async\Group` with inherited stdio and extra descriptors for IPC.
- Send a signal with `Process::signal()`. `Process::await()` returns `Exited` with the exit code
  or `Signaled` with the terminating signal.
- Pass a `Process` as an `Awaitable<Exited|Signaled>` to code that only needs the exit status.
