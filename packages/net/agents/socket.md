# Socket I/O and TLS

## Reads and shutdown

- TLS shutdown can arrive as a TLS record while the TCP connection stays open. Wait for read readiness
  on TLS and confirm shutdown by reading through the TLS stream. Check buffered input before subscribing.
  A caller that defers this check with `queue()` owns its cancellation separately from the socket.
- Let the watcher own the socket's pending shutdown callback. Return its cancellation closure directly.
  Close the stream in `finally`. Releasing an object captured by the callback can throw.
- Read first, wait only on an empty read, never the other way round. TLS keeps decrypted bytes inside OpenSSL
  where the event loop cannot see them, so waiting for readability first would hang with data pending.
  The PHP read buffer is off (`stream_set_read_buffer(0)`) for the same reason and so that `enableTls()` finds
  no plaintext bytes read ahead.
- As in [thesis/io's `Stream`](../../io/agents/streams.md), keep `isReading` set throughout `read()`.
  An overlapping read throws `ConcurrentRead` even when bytes have arrived for the pending read.
  Otherwise it could take those bytes and leave the pending read waiting.
- Limit each `fread()` to 1 MiB (`MAX_READ`). PHP allocates the whole length before reading. An unchecked
  length from a header could cost that much memory before a byte arrives.

## Writes

- If `write()` fails or is cancelled after sending some bytes, close the socket. Leave it intact if nothing
  was committed. A pending TLS record counts as committed even if PHP reports zero bytes.
  Interrupting `writeSome()` with a pending record keeps reads available and rejects later non-empty writes.
  A short positive TLS write may already have started the next record. Finish the bounded slice offered to PHP
  before returning from `writeSome()` or handing the socket to another writer.
- Writes and half-closes take the same mutex before pacing or touching the socket. `tryWrite()` and
  `enableTls()` check `isLocked` so they cannot overtake a writer that has the lock but has yet to resume.
  After an `fwrite()` that sent nothing, retry with the same bytes. OpenSSL has made a record of them
  and sends it first.
  PHP turns on `SSL_MODE_ACCEPT_MOVING_WRITE_BUFFER` and `SSL_MODE_ENABLE_PARTIAL_WRITE`, so a retry
  can use another buffer or a shorter chunk that holds the record.
- Treat `fwrite()` returning 0 *with* an error as failure. OpenSSL can report a broken pipe this way
  without returning `false`. Waiting for writability would spin forever.
- `tryWrite()` returns zero when a writer holds the socket or the pacer would yield. A positive result
  counts only the bytes accepted by that call. A caller sending the rest owns the partial-write cleanup.
  During or after a TLS handshake, use `write()` or `writeSome()` so it owns the OpenSSL record until the retry.
- Allocate the write mutex only on the first write that can suspend or on half-close. A prototype using
  `Mutex::acquire()` instead of a flag and a channel took 1584 ns instead of 1378 ns for a 64-byte Unix
  socket write and peer read with one writer, and 2702 ns instead of 2932 ns with two writers
  (nine runs on PHP 8.6.0 aarch64 without OPcache). The mutex owns the queue and cancellation during handover.

## Handshakes and certificates

- Give each stream its own context with `stream_context_create()`. PHP otherwise shares the default context
  across streams, leaking options set by `enableTls()`, including trusted CAs, into other connections.
  Accepted sockets share their server's context. `ServerTls` captures the peer certificate only when the handshake
  requires one (`clientCaFile`). `Socket::readTlsInfo()` reads it right after the handshake, before any suspension.
  Otherwise the certificate in the shared context may be another connection's.
- Close the socket on a failed or cancelled handshake. A second `enableTls()` during a handshake throws
  `LogicException` (`$tlsStarted`). Otherwise the second call waits forever and mixes records with the first.
- `enableTls()` is explicit and `accept()` does no handshake: a slow client must not stall the accept loop,
  and plaintext-first protocols need the upgrade anyway.
- TLS context options that are the defaults of PHP are not set: compression is off (`disable_compression`),
  a server picks the cipher in its own order (`honor_cipher_order`).
- `Internal\TlsContext::certificateOptions()` always has `local_pk`, the certificate file if the key is in it:
  a certificate of `SNI_server_certs` without one fails every handshake that picks it.
- Rejected: forbidding `ALPN` with SNI certificates at construction. PHP loses ALPN only on connections
  that select an SNI certificate. These use the default protocol and still succeed. See [TLS](../README.md#tls).

## PHP streams and ext-sockets

- Keep streams for TLS. Use optional ext-sockets to read `SO_ERROR` after a failed connect and set
  `SO_LINGER` on TCP abort. A plain read reset has no message since PHP raises none.
- Only `Socket::abort()` asks TCP to discard queued output. A normal close lets the kernel finish sending.
  PHP cannot import an active TLS stream into ext-sockets. Disable crypto only at the point of abort,
  with no further I/O or suspension before close. PHP 8.6 can return false even when the import then succeeds.
- Rejected: importing a plaintext TCP stream into ext-sockets for `socket_recv()` and `socket_send()`,
  then using the original stream for readiness and TLS. Against `d3043d3`, a ready write saved about 56 ns
  in a local TCP control. On the HTTP Arena mix, nine equal-duration pairs returned only 0.19% more responses
  in total, and the last block lost throughput in two of three pairs.
- Rejected: replacing plaintext `fread()` with `stream_socket_recvfrom()`. On Linux with PHP 8.6,
  the latter returned false without a PHP error for both a socket with no bytes ready and a TCP reset.
  The reader needs to distinguish those results to wait or report a failed read.

## Tests

- Certificates are generated per process by `certificate()` in `tests/helpers.php`: self-signed CAs valid for
  their name, `localhost` and both loopback IP addresses.
- Keep both ends of a `Socket::pair()` or `tcpPair()` in variables: an end that goes out of scope closes,
  and the other sees EOF.
- ClientTls and ServerTls cannot stop at TLS 1.2, so the tests of TLS 1.2 (ciphers, the cipher order, the minimum
  versions) talk to a peer of plain PHP streams in `TlsTest`, polled with `delay()`: a blocking accept or handshake
  would stop the event loop and prevent the async peer from running.
