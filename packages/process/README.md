<!-- #region title -->
# Thesis Process
<!-- #endregion title -->

<!-- #region description -->
Group-owned Unix worker processes with signal handling and inherited IPC descriptors.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/process/php)](https://packagist.org/packages/thesis/process)
[![Release](https://img.shields.io/github/v/release/thesis-php/process)](https://github.com/thesis-php/process/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/process/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=process)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/process/src)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/process`](https://github.com/thesis-php/thesis/tree/main/packages/process).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Run a Unix worker in a group of [thesis/async](https://github.com/thesis-php/async).
The group owns the child until it exits. When the group closes, it kills and reaps any worker still running.

## Launch a worker

Install with `composer require thesis/process`. Requires PHP 8.6 on Unix with ext-pcntl.

Pass the command as an array of arguments. The child inherits standard input, output and error.
Use an extra descriptor for the worker protocol so that logs can still go to stderr.

```php
use Thesis\Async\Group;
use Thesis\Io\Stream;
use Thesis\Process;
use Thesis\Process\Exited;
use Thesis\Process\Signaled;
use function Thesis\Async\async;

$status = async(static function (Group $group) {
    [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $ipc = new Stream($parent);

    try {
        $worker = Process::start(
            group: $group,
            command: [PHP_BINARY, __DIR__.'/worker.php'],
            descriptors: [3 => $child],
        );
    } finally {
        fclose($child);
    }

    $ipc->write("ping\n");
    $reply = $ipc->read(1);
    $ipc->close();

    return $worker->awaitExit();
});

echo match (true) {
    $status instanceof Exited => "Worker exited with code {$status->code}.\n",
    $status instanceof Signaled => "Signal {$status->signal} terminated the worker.\n",
};
```

The parent uses `thesis/io` for its non-blocking connection. In `worker.php`:

```php
$ipc = fopen('php://fd/3', 'r+');
if (fgets($ipc) === "ping\n") {
    fwrite($ipc, '!');
}
```

Pass `cwd` to choose the working directory. The child inherits the parent's environment by default.
Passing `env` supplies the whole child environment.

Descriptor values must be open native files, pipes or socket streams. Use `tmpfile()` for a temporary file.
The caller owns these streams and can close its copy after startup. Each child inherits stdio and the requested
streams. Other open descriptors above 2 are redirected to `/dev/null` so a sibling cannot keep an IPC channel alive.
Launch needs a readable `/dev/fd` or `/proc/self/fd` and a spare descriptor for each mapping until spawn completes.

Use `$worker->pid` for logging and `$worker->signal(SIGTERM)` to request shutdown.
`awaitExit()` returns the same object to every waiter. A normal exit returns `Exited`, even when the
exit code is nonzero. A signal that terminates the worker returns `Signaled`. For example, `exit(143)`
produces `new Exited(143)`, while termination by `SIGTERM` produces `new Signaled(SIGTERM)`.

Cancelling a wait leaves the child running under its group. For a graceful pool shutdown,
send the workers their shutdown message and wait for them before leaving the group.
