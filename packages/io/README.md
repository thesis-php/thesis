<!-- #region title -->
# Thesis IO
<!-- #endregion title -->

<!-- #region description -->
Binary buffers and non-blocking streams for PHP.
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
[Documentation](https://thesis-php.github.io/thesis/io/)

> This read-only repository mirrors
> [`packages/io`](https://github.com/thesis-php/thesis/tree/main/packages/io).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Prefix a message with its length in bytes. The receiver can then read exactly one message from a stream.

```php
use Thesis\Io\Buffer;

$message = 'ping';
$frame = new Buffer();
$frame->writeUint16(\strlen($message))->write($message);

echo bin2hex($frame->drain()); // 000470696e67
```

## Installation

```shell
composer require thesis/io
```

## Decoding

The first two bytes, `00 04`, give the length of the payload. A buffer uses network byte order (big endian) by default.
For a little-endian format, pass `Order::Little` from the `Thesis\Io` namespace to the constructor.

```php
$frame = new Buffer(bytes: "\x00\x04ping");
$length = $frame->readUint16();

echo $frame->read($length); // ping
```

Each read advances the cursor. Use `peek($length)` to look ahead, `skip($length)` to discard bytes and
`slice($length)` to read a nested message into a separate buffer with the same byte order.
`count()` gives the number of unread bytes. `drain()` returns those bytes and clears the buffer.

## Length prefixes

When you only know the length after writing the payload, reserve space for the prefix and fill it in afterwards.

```php
$frame = new Buffer();
$mark = $frame->reserve(2);

foreach (['pi', 'ng'] as $chunk) {
    $frame->write($chunk);
}

$frame->patchUint16($mark, $frame->sizeSince($mark) - 2);
```

`sizeSince()` includes the reserved bytes. Match the patch width to the prefix (8, 16, 32 or 64 bits).
Finish patching before calling `fill()`, `flush()` or `drain()`, which can invalidate the mark.

## Supported types

| Value | Write | Read |
| --- | --- | --- |
| Signed integer | `writeInt8/16/32/64()` | `readInt8/16/32/64()` |
| Unsigned integer | `writeUint8/16/32/64()` | `readUint8/16/32/64()` |
| 32-bit float | `writeFloat()` | `readFloat()` |
| 64-bit float | `writeDouble()` | `readDouble()` |
| Unsigned varint | `writeUvarint()` | `readUvarint()` |
| Zigzag signed varint | `writeVarint()` | `readVarint()` |

The integer suffix is the width in bits, as in `readUint16()`. Varints take one to ten bytes.
Use the unsigned form for a raw 64-bit pattern and the zigzag form for signed values near zero.

## Streams

A `Reader` returns up to the requested number of bytes per read. To decode the same length-prefixed message from a
reader, use `fill()` before each field. It waits until enough bytes are buffered and keeps any extra for the next read.

```php
use Thesis\Io\StringReader;

$reader = new StringReader("\x00\x04ping");
$in = new Buffer();
$in->fill($reader, 2);
$length = $in->readUint16();
$in->fill($reader, $length);

echo $in->read($length); // ping
```

`StringReader` reads from memory without suspending. Its `$size` is the total length, including bytes already read.
For a file, pipe or connected socket that your process owns, pass the PHP stream resource to `new Stream($resource)`.
A `Stream` makes the resource non-blocking and waits through [thesis/async](https://thesis-php.dev/async/).
A wait on the main thread drives the loop. In a task, cancellation interrupts a suspended read or write.
Each read returns at most 1 MiB. Even when a resource stays ready, repeated operations yield to other tasks.

For a plain Unix socket without filters, `new Stream($resource, unbuffered: true)` lets the event loop
skip PHP buffer checks on epoll. Use this option only when reads never leave bytes in PHP's stream buffer.
By default the loop checks for buffered bytes because some stream wrappers ignore requests to disable buffering.

## Stream contracts

### Reader

Reads 1 to `$max` bytes, waiting if necessary. Pass a positive limit. A clean end of input returns `null`.
A failed or cancelled read consumes no bytes.

```php
interface Reader
{
    public function read(int $max): ?string;
}
```

### Writer

Writes all the bytes, waiting for room if necessary. An empty string is a no-op.
Retry a failed or cancelled write only if you know it sent no bytes.

```php
interface Writer
{
    public function write(string $bytes): void;
}
```

### Closer

Releases owned resources without draining unread input. Repeated calls have no further effect.
Use `Thesis\Io\close($stream)` when a reader or writer may implement this interface.

```php
interface Closer
{
    public function close(): void;
}
```

## Standard streams

Use `stdin()` for input, `stdout()` for output and `stderr()` for diagnostics. Each returns the same stream on every
call and preserves the descriptor's blocking mode for the shell and other processes that share it.

```php
use function Thesis\Io\stdin;
use function Thesis\Io\stdout;

$in = new Buffer();
$in->fillUntil(stdin(), "\n");
stdout()->write(strtoupper($in->readUntil("\n")) . "\n");
```

`fillUntil()` waits for a delimiter. `readUntil()` consumes it and returns the bytes before it.
On its own, `readUntil()` returns `null` and consumes nothing if the delimiter is missing.
Write consistently through `stdout()` when order matters. Output from [`echo`](https://www.php.net/echo)
can interleave with a suspended write.

## Errors

- A transport failure throws `ReadFailed` or `WriteFailed`. Closing a local `Stream` makes pending and subsequent
  reads and non-empty writes throw `StreamClosed`. Catch `IoException` to handle these failures together.
- A `Stream` closes itself if a write throws after sending some bytes. Standard output and error stay open.
  If `Buffer::flush()` throws, it restores the entire batch ahead of any unread bytes appended during the write.
- An exact buffer read past the end throws `UnexpectedEof` and leaves the cursor in place. If a stream ends early,
  `fill()` and `fillUntil()` throw the same exception. Bytes already buffered remain available.
- `fillUntil()` throws [`OverflowException`](https://www.php.net/OverflowException) if the delimiter does not end
  within the limit. The default is 64 KiB including the delimiter. Pass `maxLength` to set a protocol-specific limit.
- `readUint64()` throws `OverflowException` for values above
  [`PHP_INT_MAX`](https://www.php.net/reserved.constants#constant.php-int-max).
  `readUvarint()` preserves the same high bit in a negative integer. Validate values before writing them to narrower
  integer fields. The buffer checks those ranges with [`assert()`](https://www.php.net/assert).

## Fiber safety

Different fibers can take turns reading. An overlapping read throws `ConcurrentRead` immediately and leaves the
pending read running. A duplex stream can still write during a read. To implement a reader that may suspend,
extend `ExclusiveReader` and implement `protected function doRead(int $max): ?string`. Its final `read()` guards
the whole operation and releases the guard even if `doRead()` throws.

Concurrent writes to a `Stream` never interleave. Only one fiber can flush a given buffer at a time.
A second `flush()` during the first throws [`LogicException`](https://www.php.net/LogicException).
