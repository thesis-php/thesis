# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `Socket::fromTcpStream()` and `Socket::fromUnixStream()` take ownership of connected plaintext PHP streams.

- Open sockets with `Socket::connect()`, `Socket::connectUnix()`, `Socket::pair()`, `SocketListener::listen()`,
  `SocketListener::listenUnix()` or `UdpSocket::bind()`.

- `Socket::abort()` closes a socket and requests a TCP reset to discard queued output when available.

- `Socket::connectPeer()` opens another connection to the selected TCP or Unix peer without a DNS lookup.

- `UdpSocket::bind()` opens a UDP socket to send and receive whole datagrams with IPv4 or IPv6 peers.

- `Socket::writeSome()` reports partial progress on plaintext and TLS connections. Cancelling it during a pending TLS record
  preserves reads. Cancelling a full `write()` with a pending record closes the socket.

- Socket waits, connection attempts, DNS lookups and cancellation use `thesis/async`.

- Watch for peer shutdown with `Socket::onReadHangUp()`. Call the returned closure to unsubscribe.

- Override `ClientTls::$peerName` on a cloned configuration for a TLS tunnel.

- `Socket::tryRead()` reads available bytes immediately and returns null when it would have to wait.

- `Socket::tryWrite()` sends available plaintext bytes immediately and returns their count.
- The package provides non-blocking TCP, UDP and Unix sockets, TLS and asynchronous DNS.
  The task tree controls cancellation.
- Unix listeners remove their socket file after a working directory change and skip a socket file already replaced at cleanup time.
- TLS accepts bracketed and unbracketed IPv6 hosts with a matching IP certificate.
- `Socket::connect()` uses `HostResolver\Dns::system()` by default and accepts a custom `HostResolver`.
- Socket writes and half-closes run in call order. Closing during a TLS handshake raises `SocketClosed`.
- Concurrent lookups of a name fill one DNS cache entry, bounded by the TTLs of its addresses and CNAMEs.
  If one family times out, its next lookup retries.
- `Socket::connect()` starts TCP attempts as DNS families answer and reports IPv6 endpoints in brackets on failure.
- `SocketListener::awaitClose()` waits for listener shutdown without accepting a socket.
- `InetAddress::fromString()` parses a numeric IP address with a port.
