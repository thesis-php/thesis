<!-- #region title -->
# Thesis Demo
<!-- #endregion title -->

<!-- #region description -->
A small HTTP server with console logging that shows how concurrent requests overlap.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/demo/php)](https://packagist.org/packages/thesis/demo)
[![Release](https://img.shields.io/github/v/release/thesis-php/demo)](https://github.com/thesis-php/demo/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/demo/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/demo`](https://github.com/thesis-php/thesis/tree/main/packages/demo).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

This small HTTP server shows how requests overlap while a handler waits. Open the
[home page](http://127.0.0.1:18080/) for links to the demo routes.
`GET /wait/250ms` waits for the requested duration and returns `Waited for 250ms`. With no duration, `GET /wait` returns `Waited for 0s`.
`GET /error` throws an exception so you can see how the server handles a failed request.

## Run

Use 64-bit PHP 8.6 with `Io\Poll\Context` and ext-pcntl on Unix. Once the split is on Packagist, install
the development version with Composer.

```sh
composer create-project thesis/demo demo dev-main
cd demo
php app.php
```

Install the development dependencies to run the demo. Its entry point uses `thesis/async-trace` to record server tasks.

To restart the installed server automatically whenever you save `app.php` or [public/index.html](public/index.html), start it with
[thesis/hot-reload](https://github.com/thesis-php/hot-reload).

```sh
vendor/bin/hot-reload --watch app.php --watch public/index.html -- php app.php
```

The server listens on all IPv4 interfaces on ports 18080 (HTTP) and 18443 (HTTPS).
The demo ships a self-signed localhost certificate and its private key for local development.
From the installed project, verify HTTPS on port 18443 with:

```sh
curl --cacert tls/localhost.crt https://localhost:18443/wait
```

From the monorepo root, run `make install`, then publish both ports on loopback:

```sh
docker compose run --rm -p 127.0.0.1:18080:18080 -p 127.0.0.1:18443:18443 php php packages/demo/app.php
```

To save the recording in the checkout and watch it from the host, run:

```sh
docker compose run --rm -p 127.0.0.1:18080:18080 -e THESIS_TRACE_PATH=/workspace/demo php php packages/demo/app.php
```

Each request handler runs in a task named after its method and path, such as `GET /wait/250ms`.
Press Ctrl-C, then open the printed Studio link. Compose maps `/workspace` to the checkout for console and editor links.
With the command above, the snapshot is `demo.html` in the checkout. Without the environment variable, open `var/traces/packages/demo/app.html`.

To watch the demo in Docker, run this from the same directory:

```sh
docker compose run --rm -p 127.0.0.1:18080:18080 -p 127.0.0.1:18443:18443 php \
    packages/hot-reload/bin/hot-reload --watch packages/demo/app.php --watch packages/demo/public/index.html \
    -- php packages/demo/app.php
```

## Compare requests

In another terminal, send the same eight requests sequentially and then concurrently.

```sh
time curl -fsS 'http://127.0.0.1:18080/wait/25[0-7]ms'
time curl -fsS --parallel --parallel-immediate 'http://127.0.0.1:18080/wait/25[0-7]ms'
```

On an idle machine, expect about two seconds for the first command and about 250 ms for the second.
The console shows the path and duration of each finished request. Press Ctrl+C to stop the server.

The server and logger are wired in [app.php](app.php).
