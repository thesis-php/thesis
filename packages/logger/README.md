<!-- #region title -->
# Thesis Logger
<!-- #endregion title -->

<!-- #region description -->
Non-blocking PSR-3 logging with JSON and console output.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/logger/php)](https://packagist.org/packages/thesis/logger)
[![Release](https://img.shields.io/github/v/release/thesis-php/logger)](https://github.com/thesis-php/logger/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/logger/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=logger)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/logger/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dlogger)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=logger)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/logger/)

> This read-only repository mirrors
> [`packages/logger`](https://github.com/thesis-php/thesis/tree/main/packages/logger).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```php
use Thesis\Logger;

use function Thesis\Io\stderr;

date_default_timezone_set('Europe/Moscow');

$logger = new Logger(stderr());
$logger->info('Worker {worker} is ready', ['worker' => 3]);
```

```json
{"time":"2026-12-09T12:00:00.123456+03:00","level":"info","message":"Worker 3 is ready","context":{"worker":3}}
```

## Installation

```shell
composer require thesis/logger
```

## Output formats

For terminal output, pass `Formatter\Console` to `Handler\Stream`.

```php
use Thesis\Logger\Formatter;
use Thesis\Logger\Handler;

$handler = new Handler\Stream(stderr(), new Formatter\Console());
$logger = new Logger($handler);
$logger->info('Worker {worker} is ready', ['worker' => 3]);
```

```text
[2026-12-09T12:00:00.123456+03:00] INFO Worker 3 is ready
```

Pass `colors: false` to `Formatter\Console` for plain text or `removeUsedContextFields: false` to print every field.
For a custom format, implement `Thesis\Logger\Formatter` and pass it to `Handler\Stream`. Return one formatted record
from `format()`. The handler appends the newline.

## Log levels

The default minimum level is `info`. To include debug messages, lower the threshold when creating the logger.

```php
use Psr\Log\LogLevel;

$logger = new Logger(stderr(), minLevel: LogLevel::DEBUG);
```

## Timestamps

Both formatters write [RFC 3339](https://www.rfc-editor.org/rfc/rfc3339.html#section-5.6) timestamps.
Pass a [PSR-20](https://www.php-fig.org/psr/psr-20/) clock to set the time source or timezone.

```php
use Thesis\Time\WallClock;

$clock = new WallClock(new \DateTimeZone('UTC'));
$logger = new Logger(stderr(), clock: $clock);
```

## Message context

Scalar values fill matching `{key}` placeholders. Missing keys stay in the message. To log an exception with its
type, message, file and line, pass it under the [PSR-3](https://www.php-fig.org/psr/psr-3/#13-context) `exception` key.

```php
$logger->error('Worker stopped', ['exception' => $error]);
```

Other objects, arrays and resources appear as their type. Non-finite floats become `null`. The logger considers
the first 32 context entries and skips keys longer than 128 bytes, keys starting with a NUL byte and invalid UTF-8 keys.
It truncates text to 1024 bytes. A non-scalar exception message appears as its type. Unset file and line fields
become `''` and `0`.

## Suppressed exceptions

If a transaction and its rollback both fail, use
[Thesis Suppressed](https://thesis-php.dev/suppressed/#attaching-failures) to attach the rollback error.
Log the original exception.

```php
use Thesis\Suppressed;

$error = new \DomainException('Duplicate order');
Suppressed::add($error, new \RuntimeException('Rollback failed'));
$logger->error('Transaction failed', ['exception' => $error]);
```

The JSON record contains this `context.exception` object.

```json
{
  "type": "DomainException", "message": "Duplicate order",
  "file": "/workspace/order.php", "line": 14,
  "suppressed": [
    {
      "type": "RuntimeException", "message": "Rollback failed",
      "file": "/workspace/order.php", "line": 15
    }
  ]
}
```

Both formatters include the first 32 direct failures in the order you attached them and omit `suppressed` when empty.

## Errors and fibers

Use a [PSR-3](https://www.php-fig.org/psr/psr-3/#11-basics) level for both `minLevel` and `log()`. An unknown level throws
[`Psr\Log\InvalidArgumentException`](https://github.com/php-fig/log/blob/3.0.2/src/InvalidArgumentException.php).
Formatting and write errors propagate to the caller.

The stream handler captures the timestamp before casting a [`Stringable`](https://www.php.net/Stringable) message.
During capture, formatting and writing, it ignores recursive calls on the same fiber. Other fibers can log through
the same handler.
