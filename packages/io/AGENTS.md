# thesis/io

`Buffer` supports typed big-endian and little-endian encoding and varints. The package defines `Reader`,
`Writer` and `Closer` interfaces. `Reader\Bytes` reads a string in memory. `Stream` wraps a
non-blocking PHP resource, while `stdin()`, `stdout()` and `stderr()` expose the standard streams.
See the [README](README.md) for the APIs and their design decisions.

Read [streams.md](agents/streams.md) before working on `Stream`, `SharedStream`, standard I/O or their tests.
When fixing `Stream`, check [thesis/net's `Socket`](../net/AGENTS.md) for the same bug.

## Invariants that must not be broken

### Buffer

- `Buffer` is the hot path of every binary protocol. Justify changes with a benchmark.
  Keep the measured optimizations and their comments (properties with defaults instead of `readonly`, bounds
  checks folded into the byte fetch, `chr()` instead of `pack()` for 1–2 bytes, `clone` in `slice()`).
  Use `clone $this` and assignments in `slice()`. The array in `clone($this, [...])` makes it 33–43% slower.
- PHP 8.6's `<` and `>` modifiers let `\unpack()` decode signed integers directly. Use fully qualified
  `\pack()` and `\unpack()` and select the format at the call site to avoid initializing six properties.
  Keep the 16-bit byte operations. On PHP 8.6.0, `s<` and `s>` took 33–35% longer to read and 13–14% longer to write.
- Reads take O(1) by advancing the cursor. Only `fill()` discards consumed bytes.
- An exact buffer read past the end throws `UnexpectedEof` and leaves the cursor where it was.
- Use only `assert()` for range checks on writes. A runtime `if` would cost time in production.
- `readUint64()` throws `\OverflowException` above `PHP_INT_MAX`. Varints keep the raw 64-bit pattern.
- Marks of `reserve()` are absolute positions, invalidated by `fill()`, `flush()` and `drain()`.

### Readers, writers and closers

- `Reader::read()` returns 1 to `$max` bytes or `null` at EOF. Throw `ReadFailed` on a transport error,
  including a reset. A protocol may treat EOF between messages as a clean close. Calling `close()` on
  the reader before or during a read makes it throw its own `IoException` (`StreamClosed`, `SocketClosed`).
  `Writer::write()` writes all bytes. `Closer::close()` is idempotent and does not drain input.
- At most one `read()` per reader may be in progress. Different fibers may take turns. Every reader rejects an
  overlapping call immediately with `ConcurrentRead` and leaves the pending read in progress. A reader that can
  suspend or call user code guards the read before it can yield or be reentered. The write and close contracts
  apply during a pending read. Extend `Reader\Exclusive` to share this guard across implementations.
- `Reader\Bytes::$size` is the total size in bytes, including bytes already read. `Reader\Bytes` advances an
  offset into the original string and reads without suspending the fiber.
- A read that throws, including `Cancelled`, consumes nothing. `Buffer::fill()` relies on this to avoid losing bytes.
  A decorator updates its state only after the inner read returns.
- An exception after a partial write leaves the writer unusable (`Stream` closes itself). Retrying could
  duplicate bytes or leave a gap. Only stdio can continue because it has no message boundaries.
- `Buffer::flush()` drains first to avoid writing or losing bytes another fiber appends during the write.
  On failure restore the drained bytes before the new bytes. A second `flush()` during the wait throws
  `LogicException` because two failures could restore bytes in the wrong order.
- Another fiber can read from the buffer during a wait. After each read, `fill()` and `fillUntil()` recompute
  how many bytes are missing. If the buffer changed during the wait, `fillUntil()` searches it all again.
- `Buffer`, `Order` and the interfaces are independent of the event loop. A reader or writer propagates
  cancellation from its own runtime. The resource and standard streams use thesis/async.

## Decisions

- When a reader or writer may own resources, check `instanceof Closer` at the call site.
  A public helper would only repeat this check.
- Keep thesis/async for stdio and process streams. Moving them elsewhere would scatter streams across packages.
  Rejected: dropping the event loop for synchronous `Buffer` users (a protobuf codec in FPM).
  Async and time are pure PHP and cost them only files in `vendor/`.
- Defer zlib streams and in-memory pipes until HTTP needs them (`Content-Encoding` or a request body written
  by a parser and read by a handler). No other user needs them. WebSocket permessage-deflate uses raw deflate
  per message via `deflate_add()`, MongoDB compresses whole messages and protocol tests use thesis/net's
  `Socket::pair()`. Send values between fibers through thesis/async's `Channel`.

## Tests

- `BufferFuzzTest` compares `Buffer` with the deliberately naive `ReferenceBuffer` on random sequences of operations.
  A new `Buffer` method gets a counterpart in `ReferenceBuffer` with a different algorithm and joins the fuzz test.
