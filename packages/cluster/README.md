<!-- #region title -->
# Thesis Cluster
<!-- #endregion title -->

<!-- #region description -->
TCP load balancing with round robin, least connections or port sharing.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/cluster/php)](https://packagist.org/packages/thesis/cluster)
[![Release](https://img.shields.io/github/v/release/thesis-php/cluster)](https://github.com/thesis-php/cluster/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/cluster/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=cluster)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/cluster/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dcluster)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=cluster)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/cluster/)

> This read-only repository mirrors
> [`packages/cluster`](https://github.com/thesis-php/thesis/tree/main/packages/cluster).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Start four workers on one TCP port. Each new connection goes to the next worker in turn.
One worker handles every request on that connection, including HTTP keep-alive requests.

```php
use Thesis\Cluster;
use Thesis\Cluster\Distribution;
use Thesis\Net\InetAddress;

$cluster = new Cluster(
    bind: new InetAddress('127.0.0.1', 8080),
    command: [PHP_BINARY, __DIR__ . '/worker.php'],
    workers: 4,
    distribution: Distribution::RoundRobin,
);
```

## Installation

```sh
composer require thesis/cluster
```

For the HTTP example, install `thesis/http-server` too. Both scripts load Composer's autoloader.

## Parent process

Add this to the script above. Have your process manager send the shutdown signal to the parent.

```php
use Thesis\Async\Group;
use function Thesis\Async\async;
use function Thesis\Async\awaitShutdownSignal;

async(static function (Group $group) use ($cluster) {
    $cluster->start($group);
    awaitShutdownSignal();
    $cluster->stop();
});
```

`start()` waits until all workers have called `ready()`. Pass port zero to let the OS pick a port.
Use `$cluster->address` for the bound address while the cluster is running.

## HTTP worker

In `worker.php`, give the server the worker's listener. Each worker runs its own application.
A connection limit on the endpoint applies separately to each worker.

```php
use Thesis\Async\Group;
use Thesis\Cluster\Worker;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Config\AcceptorEndpoint;
use Thesis\Http\Server\Response;
use function Thesis\Async\async;

async(static function (Group $group) {
    $worker = Worker::connect();
    $endpoint = new AcceptorEndpoint($worker->listen(...));
    $server = new Server(
        config: new Config($endpoint),
        handler: static fn() => Response::text('Hello!'),
    );

    $server->start($group);

    try {
        $worker->ready();
        $worker->awaitStop();
    } finally {
        $server->stop();
    }
});
```

For another TCP protocol, call `$worker->listen()` once per listener and use the returned
`Thesis\Net\Acceptor` in your own
[accept loop](https://thesis-php.dev/net/#accepting-connections). Start the loop in the worker's group,
call `ready()`, then wait for `awaitStop()` before closing the listener and draining active connections.
The zero-based `$worker->index` identifies this process within the cluster.
Call `awaitStop()` immediately after `ready()`. With least connections, the worker sends reports
to the parent while it waits for shutdown.

## Multiple listeners

To serve HTTP and HTTPS with the same workers, pass a list of addresses to the parent.

```php
$cluster = new Cluster(
    bind: [
        new InetAddress('0.0.0.0', 8080),
        new InetAddress('0.0.0.0', 8443),
    ],
    command: [PHP_BINARY, __DIR__ . '/worker.php'],
    workers: 4,
);
```

In the worker, select each listener by its position in `bind`, starting at zero.
Use this configuration in the HTTP worker above. The worker handles [TLS](https://thesis-php.dev/net/#tls)
on the second listener.

```php
use Thesis\Net\Certificate;
use Thesis\Net\ServerTls;

$tls = new ServerTls(certificate: new Certificate('/etc/app/site.pem'));
$config = new Config(endpoints: [
    new AcceptorEndpoint($worker->listen(0, ...)),
    new AcceptorEndpoint($worker->listen(1, ...), tls: $tls),
]);
```

Open each listener once, in any order, and keep all of them open until `ready()`.
`listen()` selects listener zero. While the cluster is running, `$cluster->addresses` lists the bound
addresses in the same order as `bind`. Its first entry is also available as `$cluster->address`.

## Distribution

Choose the policy with `distribution` in the parent. The worker script above works with all three.

- `Distribution::RoundRobin` (default) gives each worker a turn in order on each listener independently.
  It spreads connections evenly when clients stay connected for similar lengths of time.
- `Distribution::LeastConnections` chooses a worker with the fewest open connections across all listeners.
  Use it when some clients disconnect much sooner than others. If several workers tie, the parent starts
  looking just after the last worker it chose.
- `Distribution::ReusePort` lets the OS choose a worker. Each worker binds all the addresses.
  For each port set to zero, the first worker gets a port from the OS and the others share it.
  This avoids a central accept loop when clients connect frequently. The OS must support sharing the port.

For example, set `distribution: Distribution::LeastConnections` for a server with a mix of short requests
and long-lived streams. If the workers have 8, 2 and 6 connections, the second worker gets the next four
as long as no connections close. The parent counts sockets as soon as it assigns them, including those
queued for a worker. Workers report closes in batches, so the counts can briefly lag behind.
An idle keep-alive connection counts as much as a busy stream.

With round robin and least connections, the parent accepts sockets and passes them to workers.
If a worker's queue fills up, the parent waits on that listener and keeps accepting on the others.
Each connection stays with its worker for its lifetime. Workers handle application traffic and TLS directly.

With `pinWorkers: true`, the parent assigns one available CPU to each worker, in the order returned by
[`pcntl_getcpuaffinity()`](https://www.php.net/pcntl_getcpuaffinity). Pinning defaults to off.
It requires CPU affinity support and at least as many available CPUs as workers.

## Shutdown and failures

The command starts a fresh process per worker. Leave descriptor 3 for control and close reports.
Round robin and least connections use one more descriptor per listener, starting at 4 in bind order.
Standard input, output and error remain available to the application.

A failed start releases the workers and allows a retry. After a successful start, any unexpected worker exit
fails the owning group, even with exit code zero. Start a new cluster to replace it.

Call `stop()` while the group is active. It requests shutdown and waits for the workers to exit.
Use [`timeout()`](https://thesis-php.dev/async/) to bound startup or shutdown.
When the group ends, it kills and reaps any remaining workers.

## Logging

The cluster writes no logs of its own. In the parent, log readiness after `start()` and a clean shutdown
after `stop()`. Catch failures around the whole group so an unexpected worker exit reaches the same logger
as a startup failure. This example uses a [PSR-3 logger](https://www.php-fig.org/psr/psr-3/)
such as [Thesis Logger](https://thesis-php.dev/logger/).

```php
try {
    async(static function (Group $group) use ($cluster, $logger) {
        $cluster->start($group);
        $logger->info('Cluster ready on {address}', [
            'address' => (string) $cluster->address,
        ]);
        awaitShutdownSignal();
        $cluster->stop();
        $logger->info('Cluster stopped');
    });
} catch (Throwable $error) {
    $logger->error('Cluster failed', ['exception' => $error]);
    throw $error;
}
```

In a worker, include `$worker->index` and the process ID in the log context. Configure HTTP access logs
in the worker's server so each request is recorded by the process handling it.
