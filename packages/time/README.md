<!-- #region title -->
# Thesis Time
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/time/php)](https://packagist.org/packages/thesis/time)
[![Release](https://img.shields.io/github/v/release/thesis-php/time)](https://github.com/thesis-php/time/releases)
[![License](https://img.shields.io/packagist/l/thesis/time)](https://github.com/thesis-php/time/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://codecov.io/gh/thesis-php/thesis/branch/main/graph/badge.svg?component=time)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/time/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dtime)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=time)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/time/)

> This read-only repository mirrors
> [`packages/time`](https://github.com/thesis-php/thesis/tree/main/packages/time).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

This library provides PHP 8.6's [`Time\Duration`](https://wiki.php.net/rfc/duration_class) on PHP 8.2 to 8.5.
It also provides helpers for durations and [PSR-20](https://www.php-fig.org/psr/psr-20/) clocks.

Install the package with Composer:

```shell
composer require thesis/time
```

This package requires PHP 8.2.2+ and runs on 32-bit and 64-bit PHP without extensions.
Below PHP 8.4 `\RoundingMode` comes from `symfony/polyfill-php84`.

### Configure an HTTP timeout

Suppose an HTTP client reads its timeout from an environment variable. Keep the value as a
duration until you pass it to cURL, which expects a whole number of milliseconds:

```php
use function Thesis\Time\{formatDuration, parseDuration, toMs};

$timeout = parseDuration($_ENV['HTTP_TIMEOUT'] ?? '1.5005s');
$client = curl_init();
curl_setopt($client, CURLOPT_TIMEOUT_MS, toMs($timeout, RoundingMode::PositiveInfinity));

echo formatDuration($timeout); // 1.5005s with the default setting
```

With the default setting, cURL receives 1501 milliseconds. Rounding up preserves the
requested wait. It also keeps a positive timeout below one millisecond from becoming
zero, which would disable cURL's timeout.
