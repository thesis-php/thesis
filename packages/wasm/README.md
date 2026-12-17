<!-- #region title -->
# Thesis Wasm
<!-- #endregion title -->

<!-- #region description -->
Runs Thesis tasks in the browser with an experimental WebAssembly build of PHP.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/wasm/php)](https://packagist.org/packages/thesis/wasm)
[![Release](https://img.shields.io/github/v/release/thesis-php/wasm)](https://github.com/thesis-php/wasm/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/wasm/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/wasm`](https://github.com/thesis-php/thesis/tree/main/packages/wasm).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Build from this directory with Docker BuildKit. The build uses Thesis and installed dependencies from the monorepo
and cross-compiles the PHP CLI from the official PHP 8.6 image. Browser support is experimental.

```sh
docker build --build-context checkout=../.. --output type=local,dest=../../var/wasm .
php -S 127.0.0.1:8080 -t ../../var/wasm
```

Open http://127.0.0.1:8080, edit the PHP script and click **Run PHP** or press Ctrl/⌘ + Enter.
Include the opening `<?php` tag. The worker loads Composer before running your script, so you can
call the bundled Thesis packages directly. Each run starts a fresh worker. **Stop** terminates it.

The initial example starts two tasks and waits on the system clock. The 200 ms timer resumes first.

### Browser runtime

Zend fibers use Emscripten's fiber API and Asyncify. PHP's built-in poll backend waits for
timer deadlines. The demo exercises timers on an empty poll context. Diagnostics from
Emscripten include unsupported memory advice and guard-page protection calls.
