<!-- #region title -->
# Thesis Hot Reload
<!-- #endregion title -->

<!-- #region description -->
Restarts a command when files change, keeping its terminal attached.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/hot-reload/php)](https://packagist.org/packages/thesis/hot-reload)
[![Release](https://img.shields.io/github/v/release/thesis-php/hot-reload)](https://github.com/thesis-php/hot-reload/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/hot-reload/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=hot-reload)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/hot-reload/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dhot-reload)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=hot-reload)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/hot-reload/)

> This read-only repository mirrors
> [`packages/hot-reload`](https://github.com/thesis-php/thesis/tree/main/packages/hot-reload).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```shell
vendor/bin/hot-reload --watch server.php --watch src -- php server.php
```

## Installation

```shell
composer require --dev thesis/hot-reload:^0.5
```

## Usage

```text
hot-reload [--watch PATH]... [--debounce DURATION] [--] COMMAND [ARG...]
```

- `--watch PATH` watches an existing file or directory. Repeat it for each path. The watcher scans directories
  recursively and checks for changes every 200 ms. Omit this option to restart only on `SIGHUP`.
- `--debounce DURATION` sets how long to wait after the last detected edit before restarting. The default is `200ms`.
  Use `0` to restart as soon as a scan detects a change. Both options accept a space or `=` before the value.
- `--` marks the end of the supervisor's options. You can omit it when the command name is unambiguous.
- `COMMAND` is the executable to run at startup and on each restart.
- `ARG...` are optional arguments passed to the executable in order.

## Terminal and signals

The command shares the supervisor's terminal and process group. Interactive commands can open `/dev/tty` even when
standard input or output is redirected. In the foreground, Ctrl+C sends `SIGINT` to both processes and Ctrl+\ sends
`SIGQUIT` to both. The supervisor waits for the command to exit.

From a script, send `SIGTERM` to the supervisor to stop both processes. To restart the command, send `SIGHUP` to the
supervisor PID printed at startup.
