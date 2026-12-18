<!-- #region title -->
# Thesis Net
<!-- #endregion title -->

<!-- #region description -->
Non-blocking TCP, UDP and Unix sockets for PHP.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/net/php)](https://packagist.org/packages/thesis/net)
[![Release](https://img.shields.io/github/v/release/thesis-php/net)](https://github.com/thesis-php/net/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/net/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=net)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/net/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dnet)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=net)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/net/)

> This read-only repository mirrors
> [`packages/net`](https://github.com/thesis-php/thesis/tree/main/packages/net).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

TCP and Unix sockets carry a byte stream. The example below uses a connected pair of Unix sockets.
For messages with a sender address and a distinct payload, see [UDP datagrams](#udp-datagrams).

```php
use Thesis\Net\Socket;

[$sender, $receiver] = Socket::pair();

$sender->write("Hello!\n");
$sender->close();

while (null !== $chunk = $receiver->read(1024)) {
    // Hello!
    echo $chunk;
}

$receiver->close();
```

## Installation

```shell
composer require thesis/net
```

## Connecting

Use `Socket::connect($host, $port)` for TCP or `Socket::connectUnix($path)` for a Unix socket.
Use `Socket::pair()` for two connected Unix sockets.
A socket’s `localAddress` and `remoteAddress` identify the two ends of the connection.
`Socket::connect()` disables Nagle's algorithm by default so a small write can be sent immediately.

Pass a `ClientTls` to complete the TLS handshake before `Socket::connect()` returns. By default, the client checks the
server's certificate against the system CA store and the host name you supplied. Both `::1` and `[::1]`
use the IP address `::1` for certificate verification.

```php
use Thesis\Net\ClientTls;
use Thesis\Net\Socket;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

$https = Socket::connect(?, 443, tls: new ClientTls());
$socket = timeout(sec(5), $https('example.com', ...));
```

The five seconds cover DNS, connection attempts and the handshake together. To include the exchange that follows,
put the writes and reads inside the same timeout callback. Socket operations inherit cancellation from the calling task.

Use `$control = $socket->connectPeer()` to open another connection to the selected TCP or Unix endpoint,
even after closing the original socket. It skips DNS. The new socket starts in plaintext and keeps
the original host name for certificate verification if the protocol upgrades it to TLS.
Cancelling the wait closes only the new connection attempt.

If you already have a connected plaintext PHP stream, pass it to `Socket::fromTcpStream($stream, $host)`
or `Socket::fromUnixStream($stream, $peerPath)` before reading from it. The socket takes exclusive ownership,
switches the stream to non-blocking mode, disables read buffering and closes the stream when you close the socket.
For client TLS, open the stream with its own `stream_context_create()` so TLS options stay local to the connection.

Both second arguments are optional. For TCP, supply the ASCII host name or unbracketed IP address to use for
certificate verification. For Unix, supply the absolute path for `connectPeer()` if the operating system reports
a relative path or no path.

## Reading and writing

A TCP or Unix `Socket` carries a stream of bytes. One `read($max)` can return part of a message or several together.
It waits for at least one byte and returns `null` after the peer finishes sending and you have read the last byte.
For a field of known length, use `Thesis\Io\Buffer::fill()` to collect the required bytes. A cancelled read consumes
no bytes.

One fiber at a time may read a socket. An overlapping read throws `Thesis\Io\ConcurrentRead`.
Other fibers can write while a read is pending. Each `write($bytes)` sends the whole string before the next writer
takes its turn. Submit a frame in one call to keep its bytes together.

Use these methods when you need to manage partial reads or writes.

| Operation | Result |
| --- | --- |
| `tryRead($max)` | Returns available bytes immediately, or `null` if none are ready. Throws `UnexpectedEof` at EOF. |
| `writeSome($bytes)` | Waits until it can send part of a non-empty string and returns the byte count. |
| `tryWrite($bytes)` | Returns the byte count immediately. Returns zero when busy or when TLS is in use. |

On plaintext sockets, `closeWrite()` tells the peer you have finished sending and lets you read its reply.
Use `close()` to release the local socket and let TCP finish sending queued bytes.

If a transfer fails and you want to discard queued output, call `abort()` while the socket is still open.
On TCP, including TLS connections, it uses [ext-sockets](https://www.php.net/book.sockets) to request a reset.
The peer can still read bytes it already received. Unix sockets and TCP sockets where a reset is unavailable
close normally. Both `close()` and `abort()` interrupt pending reads and writes with `SocketClosed`.
Calling either method again has no effect.

To monitor a peer between messages, `awaitReadHangUp()` waits for possible shutdown and returns false on local close.
Use `onReadHangUp($callback)` for a one-shot notification. Each socket allows one pending callback.
It runs between tasks and must not suspend. Call the returned closure to unsubscribe without closing the socket.
Unsubscribing or closing the socket suppresses pending delivery, even when the callback is already queued.

TLS sockets and backends without a separate shutdown event wake on readability.
Call `tryRead()` before subscribing and again when notified. Keep any bytes it returns and subscribe only
when it returns `null`. TLS can hold decrypted bytes even when the kernel has no new event.
To defer the first check, use `Thesis\Async\queue($callback)`. Closing the socket leaves this callback queued.
Call the closure returned by `queue()` to cancel it.

## Accepting connections

Use `SocketListener::listen()` for TCP and `SocketListener::listenUnix()` for Unix sockets.
Bind a TCP listener to an IP address. Use `127.0.0.1` for local clients, `0.0.0.0` for all IPv4 interfaces,
or `::` for IPv6. An IPv6 listener also accepts IPv4 when the OS enables dual-stack sockets.

This echo server gives each connection its own task so a client waiting for data leaves the listener free to accept.

```php
use Thesis\Async\Group;
use Thesis\Io\IoException;
use Thesis\Net\SocketListener;
use function Thesis\Async\async;

$listener = SocketListener::listen('127.0.0.1', 9000);

try {
    async(static function (Group $group) use ($listener) {
        while (null !== $client = $listener->accept()) {
            $group->task(static function () use ($client) {
                try {
                    while (null !== $chunk = $client->read(8192)) {
                        $client->write($chunk);
                    }
                } catch (IoException $error) {
                    error_log($error->getMessage());
                } finally {
                    $client->close();
                }
            });
        }
    });
} finally {
    $listener->close();
}
```

Closing the listener wakes a pending `accept()` and makes it return `null`. Existing clients can finish their work.
A supervisor can wait for the listener with `$listener->awaitClose()`. To share a port across processes,
pass `reusePort: true` to each listener. For tests, port `0` lets the OS choose a free port.
Read it from `$listener->address`.

Use `SocketListener::listenUnix($path)` to accept connections by path. The path must be free when the listener starts.
The listener remembers the absolute path, so changing the working directory does not redirect cleanup.
On close it checks the socket file’s identity and skips a file already replaced. Processes sharing a path must
coordinate replacement with bind and close. Recording the identity after binding and checking it before removal
each take separate filesystem operations.
For a protocol test, `[$client, $server] = Socket::pair()` gives you two connected sockets in the same process.

## TLS

For a private CA, pass its PEM file as `ClientTls::$caFile`. For mutual TLS, also supply a client certificate:

```php
use Thesis\Net\Certificate;
use Thesis\Net\ClientTls;

$tls = new ClientTls(
    caFile: '/etc/app/ca.pem',
    certificate: new Certificate(
        certFile: '/etc/app/client.pem',
        keyFile: '/etc/app/client.key',
    ),
    alpnProtocols: ['h2', 'http/1.1'],
);
```

After the handshake, `$socket->tls->alpnProtocol` gives the negotiated protocol, or `null` if none was agreed.
For a protocol such as STARTTLS, connect in plaintext, exchange the upgrade messages, then call
`$socket->enableTls($tls)` before sending encrypted data. Give the handshake exclusive access to the socket.

On a server, run the handshake in the client task after `accept()`, before reading application data:

```php
use Thesis\Net\ServerTls;

$tls = new ServerTls(certificate: new Certificate('/etc/app/site.pem'));
$client->enableTls($tls);
```

The PEM file can contain both the certificate and its key. Set `clientCaFile` to require a client certificate.
Read the peer's leaf certificate from `$client->tls->peerCertificate`. If you use `sniCertificates` to select
a certificate by host name, PHP loses ALPN on connections that select an alternate certificate.
Use a certificate covering all the names when those clients need ALPN. TLS sockets do not support `closeWrite()`.

## UDP datagrams

Use `UdpSocket::bind($host, $port)` to bind a client or server to a local IP address.
Pass port `0` to let the OS choose a port. The assigned endpoint is available as `$socket->localAddress`.

Each `send($destination, $bytes)` takes an `InetAddress` and sends one datagram. Each `receive()` returns a
`Datagram` with the sender's address and the complete payload, which can be empty. To echo a datagram, reply
to its sender:

```php
use Thesis\Net\UdpSocket;

$socket = UdpSocket::bind('127.0.0.1', 9000);

try {
    $message = $socket->receive();
    $socket->send($message->sender, $message->bytes);
} finally {
    $socket->close();
}
```

Only one fiber may receive at a time. Cancelling a pending receive leaves the next datagram available.
Cancelling a pending send leaves the socket open and sends nothing. Closing the socket wakes pending operations
with `SocketClosed`.

For IPv6, use peers reachable without a zone identifier. PHP streams omit the incoming interface from the sender
address, so a socket bound to `::` cannot reliably reply to a link-local peer.

## DNS

`Socket::connect()` uses `HostResolver\Dns::system()` by default. The resolver reads `/etc/hosts` and
`/etc/resolv.conf`, including search domains, and queries IPv6 and IPv4 addresses concurrently.
It retries a truncated UDP reply over TCP.
Internationalized names require ext-intl for conversion to ASCII, including for TLS verification.

The first address family can start connecting while the other lookup is still running. If IPv4 answers first,
it waits up to 50 ms for IPv6. Connection attempts alternate families and start 250 ms apart, or sooner
if an attempt fails. The first success cancels the outstanding attempts and lookup. Addresses from a cancelled
lookup are available for that connection only.

Completed positive lookups are cached for their DNS TTL, up to one day. An alias expires with its earliest
CNAME or address record. If one family times out, the resolver returns the available addresses and the next lookup
queries both families again.

On a cache miss, one caller looks up the name while others wait. `DB` and `db` share a lookup. `db.` has its own
cache entry because an absolute name skips the search domains. Cancelling a waiter leaves the lookup running.
If the caller performing the lookup is cancelled, the lookup fails, or the answer has already expired
(including a zero TTL), the next waiter retries. Other names resolve independently.

To use a different resolver configuration or resolve addresses without opening a socket:

```php
use Thesis\Net\HostResolver;

$resolver = HostResolver\Dns::fromFiles('/etc/app/resolv.conf');
$addresses = $resolver->resolve('db');
```

Pass `resolver: $resolver` to `Socket::connect()` to use it for connections. A custom service directory can implement
`HostResolver`. Its `resolve(string $host): array` method returns a non-empty list of IP addresses in order of
preference, with IPv6 addresses unbracketed. For early DNS answers, pass `onAddresses` to `HostResolver\Dns::resolve()`.
The callback receives a list of addresses for each positive DNS answer. Local and cached results return directly.
An exception from the callback propagates to the caller. Waiting inside it for the same resolver to look up that
name again will deadlock.

## Handling failures

- Catch `ConnectFailed` when opening a connection and `ListenFailed` when binding a listener or a UDP socket.
  TCP connection errors show IPv6 endpoints with brackets, for example `[::1]:5432`.
  Installing ext-sockets adds the OS reason to TCP connection errors. A direct DNS lookup throws `DnsFailed`;
  `Socket::connect()` wraps it in `ConnectFailed`.
- Both `resolve()` and `Socket::connect()` can throw `Time\TimeException` if the DNS deadline exceeds the clock's range.
  A cancelled lookup or connection task can report `Thesis\Async\TaskCancelled`. This can happen inside
  `shield()` because the shield protects the caller's wait and cancellation still reaches its children.
  A caller that observes its own cancellation gets `Thesis\Async\Cancelled`.
- A failed handshake throws `TlsFailed`. A failed or cancelled handshake closes the socket.
- On a UDP socket, a failed `receive()` throws `Thesis\Io\ReadFailed` and a failed `send()` throws `Thesis\Io\WriteFailed`.
- A failed read throws `Thesis\Io\ReadFailed`. A plaintext TCP reset may carry no OS error message.
- If `write()` fails or is cancelled after committing bytes, it closes the socket because the peer may have received
  only part of the message. A pending TLS record counts as committed.
- For an upload you may cancel while still reading a response, use `writeSome()` and track the count yourself.
  If cancellation leaves a TLS record pending, reads remain available. Later non-empty writes throw
  `Thesis\Io\WriteFailed`.
