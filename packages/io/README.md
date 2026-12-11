<!-- #region title -->
# Thesis IO
<!-- #endregion title -->

<!-- #region description -->
Fast binary I/O: typed byte buffer, non-blocking streams, stdio and a string reader.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/io/php)](https://packagist.org/packages/thesis/io)
[![Release](https://img.shields.io/github/v/release/thesis-php/io)](https://github.com/thesis-php/io/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/io/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=io)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/io/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dio)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=io)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/io`](https://github.com/thesis-php/thesis/tree/main/packages/io).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

This library provides binary I/O for PHP. Its in-memory byte buffer supports typed big-endian and
little-endian encoding and varints. The package provides `Reader`, `Writer` and `Closer` interfaces for
non-blocking streams over PHP resources and standard I/O. Streams wait through
[thesis/async](https://github.com/thesis-php/async), so the task tree controls cancellation.

Binary protocol codecs work with a `Buffer`. Connections move bytes between the buffer and a socket.
These tools support protocols such as AMQP, Kafka, protobuf, gRPC and NATS.

## Installation

```shell
composer require thesis/io
```

Requires 64-bit PHP 8.6+. No extensions.

## Usage

Use `Thesis\Async\async()` for concurrent operations on `Thesis\Io\Stream` and standard I/O. A wait from the main thread drives the event loop.

### Encoding

```php
use Thesis\Io\Buffer;
use Thesis\Io\Order;

$buffer = new Buffer(); // Order::Network (big endian) by default

$buffer
    ->writeUint8(1)
    ->writeUint16(0)
    ->writeInt32(-200)
    ->writeDouble(2.5)
    ->writeUvarint(300)
    ->write('raw bytes');

$bytes = $buffer->drain(); // returns all unread bytes and clears the buffer
```

### Decoding

```php
$buffer = new Buffer(Order::Little, $bytes);

$type = $buffer->readUint8();
$value = $buffer->readInt64();
$payload = $buffer->read(16);  // exactly 16 bytes
$header = $buffer->peek(4);    // does not advance the cursor
$buffer->skip(2);
$nested = $buffer->slice(32);  // next 32 bytes as a separate Buffer, e.g. a nested message
$left = $buffer->count();      // number of unread bytes; count($buffer) works too, but is slower
```

Reading past the end throws `Thesis\Io\UnexpectedEof` and leaves the cursor where it was.

### Length prefixes known only after writing

```php
$mark = $buffer->reserve(4); // 4 zero bytes to be patched later

foreach ($table as $key => $value) {
    // write entries...
}

$buffer->patchUint32($mark, $buffer->sizeSince($mark) - 4);
```

`patchUint8()`, `patchUint16()`, `patchUint32()` and `patchUint64()` overwrite bytes in place without copying the buffer.
Marks are invalidated by `fill()`, `flush()` and `drain()`.

### Varints

```php
$buffer->writeUvarint(300);  // unsigned LEB128: protobuf varint, Kafka unsigned varint
$buffer->writeVarint(-1);    // zigzag: protobuf sint32/sint64, Kafka varint/varlong

$buffer->readUvarint();
$buffer->readVarint();
```

### Streams

`Reader::read(int $max)` returns from 1 to `$max` bytes. It returns `null` at the end of the stream
and throws `ReadFailed` on a read error such as a connection reset.
`Writer::write(string $bytes)` writes all the bytes. Both may suspend the fiber while they wait.
A cancelled read consumes no bytes. Apply the timeout in the reader's event loop:
`Stream` and standard I/O propagate `Thesis\Async\Cancelled`.

To copy a stream until EOF, check each read before passing the bytes to the writer:

```php
while (($bytes = $reader->read(8192)) !== null) {
    $writer->write($bytes);
}
```

Different fibers may take turns reading from the same reader. A reader allows only one `read()` in progress.
An overlapping call immediately throws `Thesis\Io\ConcurrentRead`. The pending read continues. On a duplex stream,
writes may proceed during a read. Closing the reader makes a pending read throw an `IoException` such as `StreamClosed`.

Custom readers can extend `Thesis\Io\ExclusiveReader` and implement `protected doRead(int $max): ?string`.
Its final `read()` guards the entire operation and releases the guard even when reading throws.

`Buffer` works with streams to provide exact reads and batched writes. If the stream ends before the required bytes or delimiter
arrive, `fill()` and `fillUntil()` throw `UnexpectedEof`.

```php
use Thesis\Io\Buffer;
use Thesis\Io\Stream;

$socket = new Stream($resource); // an already connected socket resource
$in = new Buffer();
$out = new Buffer();

// write a frame and send it in one call
$out->writeUint8(1)->writeUint16(0)->writeUint32(\strlen($payload))->write($payload)->writeUint8(0xCE);
$out->flush($socket);

// read a frame: fill() reads in large chunks until enough bytes are buffered
$in->fill($socket, 7);
$type = $in->readUint8();
$channel = $in->readUint16();
$size = $in->readUint32();
$in->fill($socket, $size + 1);
$payload = $in->read($size);
```

Line-based protocols:

```php
// the bytes before the delimiter, or null if the delimiter is not buffered yet
$line = $in->readUntil("\r\n");

if ($line === null) {
    // read from the socket only when the buffered bytes do not contain a whole line
    $in->fillUntil($socket, "\r\n"); // throws \OverflowException if no delimiter within 64 KiB
    $line = $in->readUntil("\r\n");
}
```

### Reading a string

`new StringReader($bytes)` reads a string in memory without suspending the fiber. Its `$size` gives the total number of bytes, including bytes already read.

### Streams over resources and stdio

Use `Thesis\Io\close($stream)` when a reader or writer may implement `Closer`. It calls the
stream's `close()` method when available through that interface.

`Stream` adapts a PHP stream resource that the process owns (a pipe of `proc_open()`, a file, a socket without TLS)
to `Reader`, `Writer` and `Closer`. It makes the resource non-blocking: a read waits for bytes and a write
for room in the pipe without blocking the event loop.
Concurrent writes never interleave. A write that fails after sending some bytes closes the stream.
One read returns at most 1 MiB, whatever `$max` is: PHP allocates the whole length before reading.
Reads and writes that never have to wait (a file, `/dev/null`, a fast peer) still yield to the event loop
now and then, so a loop of them does not starve the other tasks.

`stdin()`, `stdout()` and `stderr()` are streams over the standard descriptors, the same object every time:

```php
use function Thesis\Io\stdin;
use function Thesis\Io\stdout;

$line = new Buffer();
$line->fillUntil(stdin(), "\n");
stdout()->write(strtoupper($line->readUntil("\n")) . "\n");
```

The shell, other terminal jobs and child processes can share the same standard descriptor and blocking mode.
These streams preserve that mode. They read or write when `stream_select()` reports that the operation can proceed.
If the descriptor is not ready, the operation waits through the event loop.

`echo` still blocks as usual. If `stdout()` is waiting for room, `echo` may insert bytes in the middle of the
pending write. If cancellation interrupts a write after it sends some bytes, `stdout()` stays open.
The next write starts after the bytes already sent. Standard output has no message boundaries.

## Supported types

| Methods                        | PHP type | Size, bytes | Range                                                                                   |
|--------------------------------|----------|-------------|-----------------------------------------------------------------------------------------|
| `readInt8` / `writeInt8`       | `int`    | 1           | `−128 .. 127`                                                                           |
| `readUint8` / `writeUint8`     | `int`    | 1           | `0 .. 255`                                                                              |
| `readInt16` / `writeInt16`     | `int`    | 2           | `−32768 .. 32767`                                                                       |
| `readUint16` / `writeUint16`   | `int`    | 2           | `0 .. 65535`                                                                            |
| `readInt32` / `writeInt32`     | `int`    | 4           | `−2147483648 .. 2147483647`                                                             |
| `readUint32` / `writeUint32`   | `int`    | 4           | `0 .. 4294967295`                                                                       |
| `readInt64` / `writeInt64`     | `int`    | 8           | `−2⁶³ .. 2⁶³−1`                                                                         |
| `readUint64` / `writeUint64`   | `int`    | 8           | `0 .. 2⁶³−1`, see below                                                                 |
| `readFloat` / `writeFloat`     | `float`  | 4           | [32-bit IEEE 754](https://en.wikipedia.org/wiki/Single-precision_floating-point_format) |
| `readDouble` / `writeDouble`   | `float`  | 8           | [64-bit IEEE 754](https://en.wikipedia.org/wiki/Double-precision_floating-point_format) |
| `readUvarint` / `writeUvarint` | `int`    | 1 .. 10     | 64-bit pattern, see below                                                               |
| `readVarint` / `writeVarint`   | `int`    | 1 .. 10     | `−2⁶³ .. 2⁶³−1`, zigzag                                                                 |

## Design decisions

### Read cursor instead of cutting the string

Reads advance an offset instead of `substr()`-ing the consumed bytes away, so every read is O(1)
regardless of the buffer size. Consumed bytes are discarded lazily in `fill()`: immediately when everything
has been read, otherwise once they reach 64 KiB.

### Byte order per buffer

A protocol uses one byte order, so it is fixed in the constructor instead of being an argument of every call.
`pack()`/`unpack()` formats are selected once, and there is no `match` on the hot path.

### Native `int` for 64-bit values

The package requires 64-bit PHP, where `int` is exactly int64. `readUint64()` throws `\OverflowException`
for values above `PHP_INT_MAX` instead of silently returning a negative number. Varints keep the raw 64-bit pattern:
`readUvarint()` returns uint64 values above `PHP_INT_MAX` as negative `int`, the way Java's `long` does,
so that a codec can decide how to represent them.

### Range checks via `assert()`

Write methods accept plain `int` and check the range with [`assert()`](https://www.php.net/manual/en/function.assert.php):
full validation in development and zero overhead in production with `zend.assertions = -1`.

### No narrow types and no value objects

8/16/32-bit integers are native `int`: no allocations and no method calls per value,
which matters in the tight loops of protocol parsing.
