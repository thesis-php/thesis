<!-- #region title -->
# Thesis Net
<!-- #endregion title -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/net/php)](https://packagist.org/packages/thesis/net)
[![Release](https://img.shields.io/github/v/release/thesis-php/net)](https://github.com/thesis-php/net/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/net/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=net)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/net/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dnet)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=net)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/net`](https://github.com/thesis-php/thesis/tree/main/packages/net).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

This library gives [thesis/async](https://github.com/thesis-php/async) non-blocking TCP and Unix sockets.
It supports TLS, asynchronous DNS and Happy Eyeballs. Clients and servers for protocols such as HTTP,
Postgres, AMQP and NATS can use these sockets.

> **Experimental.** The API is unstable.

## Installation

```shell
composer require thesis/net
```

With ext-sockets, a failed connection says why (refused, unreachable).

## Usage

Use `Thesis\Async\async()` for concurrent network operations. A wait in the main thread drives the event loop.

### Connecting

```php
use Thesis\Io\Buffer;
use function Thesis\Async\timeout;
use function Thesis\Net\connect;
use function Thesis\Time\sec;

$socket = timeout(sec(5), static fn() => connect('rabbitmq', 5672));

$out = new Buffer();
$out->write("AMQP\x00\x00\x09\x01")->flush($socket);

$in = new Buffer();
$in->fill($socket, 7);
```

`Socket` is a `Reader`, a `Writer` and a `Closer` of [thesis/io](https://github.com/thesis-php/io): a protocol encodes into a `Buffer`
and flushes it, and fills a `Buffer` from the socket to decode.

There is no timeout parameter anywhere. Every wait is a wait of thesis/async: it is cancelled with its scope,
so `timeout()` bounds a connect, a handshake or a read like anything else, and a cancelled group stops its connections.

A host name is resolved without blocking the event loop (see [DNS](#dns)). If it has several addresses, they are tried
as [RFC 8305](https://www.rfc-editor.org/rfc/rfc8305) recommends: IPv6 and IPv4 alternate, the next attempt starts
once the previous one fails or after 250 ms, and the first to connect wins. A host without IPv6 connectivity
costs nothing, one that drops packets costs 250 ms instead of a minute.

With `DnsResolver`, a positive AAAA answer can start a connection while the A query is pending.
If A arrives first, IPv4 waits up to 50 ms for IPv6. Addresses arriving later join the pending attempts.
A successful connection cancels any remaining lookup. Only a completed lookup fills the DNS cache.

Nagle's algorithm is off (`noDelay: true`): writes are batched in a `Buffer` anyway,
and Nagle would hold back the last packet of every request.

`connectUnix('/run/postgresql/.s.PGSQL.5432')` connects to a Unix socket.

### Reading and writing

- `read(int $max)` returns the bytes that have arrived, 1 to `$max`, and waits only if there are none.
  It returns `null` once the peer closes the connection or shuts down writes and all received bytes have
  been read. A read error such as a connection reset or a TLS error throws `ReadFailed`. Calling `close()` on the
  socket makes pending and subsequent reads throw `SocketClosed`. A cancelled read consumes no bytes.
  A peer that sends without a pause does not starve the process: after a few reads that found bytes at once,
  `read()` lets the other tasks run for a tick.
- `awaitReadHangUp()` waits for possible peer shutdown in the current fiber. Local close returns false.
- `onReadHangUp($probe)` calls a non-blocking probe on possible peer shutdown. Confirm with `tryRead()`:
  the stream can still contain bytes. TLS and backends without a shutdown event use read readiness.
  The callback runs once. Register it again to wait for the next event. Closing the socket suppresses delivery.
- `tryRead(int $max)` returns `null` when no bytes are ready and throws `UnexpectedEof` at EOF.
- `write(string $bytes)` returns once every byte is handed to the OS. Any number of fibers may write: writes go
  one after another, never interleaved, so a frame written by one call stays whole.
  A write cancelled or failed after the OS accepts part of its bytes
  **closes the socket**, because the peer may have only part of a message. A pending TLS record counts as committed.
- `writeSome(string $bytes)` waits until the socket accepts part of a non-empty string and returns the number of bytes
  accepted. Use it when one fiber owns the upload and cancellation must leave the socket open for reading.
  If cancellation leaves a TLS record pending during `writeSome()`, further non-empty writes through `write()` or
  `writeSome()` throw `WriteFailed`. You can still read the response.
- `tryWrite(string $bytes)` returns how many bytes a plaintext socket accepted immediately. Pass the remainder
  to `write()` before yielding to another writer. During and after a TLS handshake it returns zero.
- Different fibers may take turns reading from the socket. An overlapping read throws `Thesis\Io\ConcurrentRead`.
  Writes may proceed during a pending read.
- `close()` closes at once; reads and writes waiting in other fibers throw `SocketClosed`.
  `closeWrite()` sends the end of the stream and keeps reading (not over TLS: PHP cannot do it).

### TLS

```php
use Thesis\Net\ClientTls;

$socket = connect('rabbitmq', 5671, tls: new ClientTls());
```

`ClientTls` verifies the certificate against the system CA store and the host passed to `connect()`.
`caFile` trusts a private CA, `certificate` is a client certificate, `alpnProtocols` negotiates a protocol:

```php
use Thesis\Net\Certificate;

$tls = new ClientTls(
    caFile: '/etc/ssl/internal-ca.pem',
    certificate: new Certificate(certFile: '/etc/app/client.pem', keyFile: '/etc/app/client.key'),
    alpnProtocols: ['h2', 'http/1.1'],
);

$socket = connect('api.internal', 443, tls: $tls);
$socket->tls?->alpnProtocol; // 'h2'
```

Protocols that start in plaintext and switch (Postgres `SSLRequest`, STARTTLS, NATS) call `enableTls()` themselves:

```php
$socket = connect($host, 5432);
$socket->write(pack('NN', 8, 80877103)); // SSLRequest

if ($socket->read(1) === 'S') {
    $socket->enableTls(new ClientTls());
}
```

A handshake that fails or is cancelled closes the socket. Nothing else may read or write during it.

### Servers

```php
use Thesis\Async\Group;
use Thesis\Net\Certificate;
use Thesis\Net\ServerTls;
use Thesis\Net\Socket;
use function Thesis\Async\async;
use function Thesis\Async\timeout;
use function Thesis\Net\listen;
use function Thesis\Time\sec;

$server = listen('0.0.0.0', 8443);
$tls = new ServerTls(
    certificate: new Certificate(certFile: '/etc/app/server.pem'),
    alpnProtocols: ['h2', 'http/1.1'],
);

try {
    async(static function (Group $group) use ($server, $tls) {
        while (null !== $socket = $server->accept()) {
            $group->task(static function () use ($socket, $tls) {
                try {
                    timeout(sec(10), static fn() => $socket->enableTls($tls));
                    handle($socket); // catches its own errors: a failure would fail the whole group
                } finally {
                    $socket->close();
                }
            });
        }
    });
} finally {
    $server->close();
}
```

`accept()` returns `null` once the server is closed, a wait in progress included, so the loop ends by itself;
cancelling the group stops it as well. It performs no handshake: one slow client must not hold up the others.
A process out of file descriptors does not spin: `accept()` backs off for up to a second and tries again.
A flood of connections does not starve the connections already accepted: `accept()` yields now and then too.

`$server->awaitClose()` lets a supervisor wait for shutdown even while the accept loop is waiting for a free slot.

To limit the connections, take a `LocalSemaphore` before `accept()` and release it when the task of the connection
ends.

`listen('::', ...)` accepts IPv4 too, unless the OS is configured otherwise (`net.ipv6.bindv6only` on Linux).

`listen()` takes an IP address: `'0.0.0.0'`, `'::'` (every interface, IPv4 too on most systems), `'127.0.0.1'`.
`reusePort: true` lets several processes share a port.
`listenUnix($path)` records the socket file's identity after binding. On `close()` the server checks that identity
before removing the file. Processes sharing a path must coordinate replacement with bind and close because the
filesystem checks and updates are separate operations.

> [!TIP]
> In tests, use `listen('127.0.0.1', 0)` to let the OS choose a free port. Read the bound address from
> `$server->address`.

`ServerTls` takes certificates per host name (`sniCertificates`) and requires client certificates with `clientCaFile`;
the client's certificate is then in `$socket->tls->peerCertificate`.

### DNS

`DnsResolver::system()` is the default resolver for `connect()`. This stub resolver follows glibc's lookup
order and reads `/etc/hosts` and `/etc/resolv.conf` (`nameserver`, `search`, `ndots`, `timeout`, `attempts`).
It sends AAAA and A queries together over UDP and retries over TCP if a reply does not fit.
If a server fails or does not reply, the resolver tries the next server. It caches answers for their TTL
up to one day. A cached alias also expires when its CNAME expires. It always resolves `localhost` to loopback. A call to `gethostbyname()` would block the whole
process during the lookup.

On a cache miss, one caller looks up the name while other callers for that name wait. If it caches an answer,
the waiters use it. If the lookup fails, is cancelled or returns an answer that has already expired,
the next waiter starts a new lookup. Other names resolve independently.

A name that does not exist is asked for again every time, never cached: in Docker or Kubernetes a service registers
its name seconds after its clients start, and they must see it at once.

An internationalized name (`Пример.test`) is asked for in its ASCII form (`xn--e1afmkfd.test`, UTS #46), and
`connect()` verifies the TLS certificate against that form. This needs ext-intl; without it, such a name fails
with `DnsFailed`.

`DnsResolver::resolve($host, onAddresses: $callback)` reports each positive DNS family answer before returning
the complete list. Local and cached results return directly. The callback runs during lookup and must finish
without waiting for another lookup of the same key on this resolver.

Another resolver implements `HostResolver` (service discovery, a fixed map in tests) and is passed to `connect()`:

```php
$socket = connect('db', 5432, resolver: DnsResolver::fromFiles('/etc/app/resolv.conf'));
```

### Tests

`socketPair()` returns two connected sockets in the process: a protocol client is tested against a fake server
in the same event loop, without a network.

## API

| | |
|---|---|
| `connect(string $host, int $port, ?ClientTls $tls, bool $noDelay = true, ?HostResolver $resolver): Socket` | TCP, Happy Eyeballs, TLS |
| `connectUnix(string $path): Socket` | Unix socket |
| `listen(string $host, int $port, int $backlog = 511, bool $reusePort = false, bool $noDelay = true): Server` | TCP server on an IP address |
| `listenUnix(string $path, int $backlog = 511): Server` | Unix server |
| `socketPair(): array{Socket, Socket}` | two connected sockets |
| `Socket`: `read()`, `tryRead()`, `awaitReadHangUp()`, `onReadHangUp()`, `write()`, `writeSome()`, `tryWrite()`, `closeWrite()`, `enableTls()`, `close()`, `$tls`, `$localAddress`, `$remoteAddress`, `$isClosed` | a connection |
| `Server`: `accept(): ?Socket`, `awaitClose()`, `close()`, `$address`, `$isClosed` | a listening socket |
| `ClientTls`, `ServerTls`, `Certificate`, `TlsVersion`, `TlsInfo` | TLS |
| `HostResolver`, `DnsResolver`: `system()`, `fromFiles()` | DNS |
| `Address`: `InetAddress`, `UnixAddress` | ends of a socket |
| `InetAddress::fromString(string $address): InetAddress` | parses `127.0.0.1:80` or `[::1]:80` |
| `ConnectFailed`, `ListenFailed`, `TlsFailed`, `DnsFailed`, `SocketClosed` extend `Thesis\Io\IoException` | exceptions |

## Limitations

- ALPN is not negotiated on a connection that gets one of `ServerTls::$sniCertificates`: PHP loses it when it switches
  the certificate, so such a client falls back to its default (HTTP/1.1 for HTTP). Use one certificate for several names.
- A TLS socket cannot be half-closed.
- A reset of a plain TCP connection is reported without the OS error: PHP raises none for a non-blocking read.
- `TlsInfo` holds the certificate of the peer, not its chain.

## TODO

- UDP sockets (DNS uses its own internally).
- TCP keepalive options: PHP has no socket context option for them, they need ext-sockets.
- `TlsInfo::$peerCertificateChain`, for pinning an intermediate CA.
- A pool of connections, for the protocol clients.
