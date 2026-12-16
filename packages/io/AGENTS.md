# thesis/io

`Buffer` supports typed big-endian and little-endian encoding and varints. The package defines `Reader`,
`Writer` and `Closer` interfaces. `StringReader` reads a string in memory. `Stream` wraps a
non-blocking PHP resource, while `stdin()`, `stdout()` and `stderr()` expose the standard streams.
Streams wait through thesis/async.
The README documents the stream and buffer APIs and their design decisions.

## Invariants that must not be broken

- `Buffer` is the hot path of every binary protocol: a change to it is justified by a benchmark, not by taste.
  Its micro-optimizations (properties with defaults instead of `readonly`, bounds checks folded into the byte fetch,
  `chr()` instead of `pack()` for 1-2 bytes, `clone` in `slice()`) are measured: keep them and their comments.
  `slice()` is `clone $this` and assignments, not `clone($this, [...])`: the array of `clone()` makes it 33-43% slower.
- Every read is O(1): the cursor advances, consumed bytes are discarded only in `fill()`.
- An exact buffer read past the end throws `UnexpectedEof` and leaves the cursor where it was.
- Range checks of written values are `assert()` only, never a runtime `if`: they cost nothing in production.
- `readUint64()` throws `\OverflowException` above `PHP_INT_MAX`, varints keep the raw 64-bit pattern.
- Marks of `reserve()` are absolute positions, invalidated by `fill()`, `flush()` and `drain()`.
- `Reader::read()` returns 1 to `$max` bytes, returns `null` at the end and throws `ReadFailed` on a transport error
  (a reset is not an end: a protocol may treat an EOF between messages as a clean close). If `close()` is called
  on the reader before or during a read, the read throws the reader's own `IoException` (`StreamClosed`,
  `SocketClosed`). `Writer::write()` writes all bytes. `Closer::close()` is idempotent and does not drain input.
- At most one `read()` per reader may be in progress. Different fibers may take turns. Every reader rejects an
  overlapping call immediately with `ConcurrentRead` and leaves the pending read in progress. A reader that can
  suspend or call user code guards the read before it can yield or be reentered. The write and close contracts
  apply during a pending read. Extend `ExclusiveReader` to share this guard across implementations.
- `StringReader::$size` is the total size in bytes, including bytes already read. `StringReader` advances an
  offset into the original string and reads without suspending the fiber.
- A read that throws, `Cancelled` included, has taken nothing: `Buffer::fill()` loses no bytes only because of it.
  A decorator keeps it too: it changes its state only after the inner read has returned.
  A write that throws after writing a part leaves its writer unusable (`Stream` closes itself):
  a retry would duplicate bytes or leave a hole. Only stdio, which has no messages, goes on after the half.
  `Buffer::flush()` puts the bytes back on a throw, before those written meanwhile: the drain comes first,
  since bytes appended by another fiber during the write must not be written or lost.
  A second `flush()` during the wait is a `LogicException`: on a failure of both, the bytes would come back
  in the wrong order.
- `fill()` and `fillUntil()` count what is missing again after every read: another fiber may read from the buffer
  while the reader waits. `fillUntil()` searches everything again once the buffer has changed meanwhile.
- `Buffer`, `Order` and the interfaces are independent of the event loop. A reader or writer propagates
  cancellation from its own runtime. The resource and standard streams use thesis/async.
- `Stream` and `SharedStream` hold the `isReading` flag for the whole `read()`, including `pace()`.
  They reject an overlapping read with `ConcurrentRead` even when bytes have arrived for the pending read.
  Otherwise an overlapping read could take those bytes and leave the pending read waiting.
- One `fread()` asks for at most 1 MiB (`MAX_READ`): PHP allocates the whole length before reading, so a length
  from a header would cost its size in memory before a byte has arrived. `Socket` of thesis/net does the same.
- Reads and writes that do not wait go through one pacer per stream that yields after 16 operations in one tick: a file, /dev/null or a fast peer
  never makes them wait, and they must not hold the event loop. The pacer yields before the operation,
  so a cancelled one has done nothing.
- `Stream` reads first and waits only on an empty read, never the other way round: a regular file or php://memory
  never has to wait, and the event loop cannot watch them at all (`Io\Poll` rejects a file). Its PHP read buffer
  is off for the same reason. Both `Stream` and thesis/net's `Socket` close the `StreamWatcher` before
  `fclose()`. Both take the write mutex before pacing or calling a stream wrapper, which can suspend
  inside `fwrite()`. Keep the lock until the write finishes, including cleanup after a partial write.
  When you fix either class, check the other class too.
- stdio is `Internal\SharedStream`, which never touches the mode of the descriptor: `O_NONBLOCK` belongs
  to the open file description, shared with the shell, the jobs of the same terminal, the children that inherit it
  and the next commands of a pipeline, and they would get `EAGAIN` while it is on (or `echo` of our own process
  would drop output). A call is made only once `stream_select()` with a zero timeout says it will not block,
  a write passes at most `PIPE_BUF` (4096) bytes, and the waits go through a `StreamWatcher`
  (`Io\Poll` leaves the mode alone, unlike libuv, which sets `O_NONBLOCK` for good).
  Toggling the mode around each call was rejected: a neighbour blocked on the same full pipe wakes with us
  and sees the flag (half of its writes failed in a measurement).
- stdio streams are over duplicates (`php://stdout` dups the descriptor in the CLI), so `close()` leaves `STDOUT` open.
  A write cancelled after a part leaves stdio open: closing would leave the process without its stdout for good.

## Decisions

- When a reader or writer may own resources, check `instanceof Closer` at the call site.
  A public helper would only repeat this check.

- io may wait through thesis/async: stdio and streams of processes need it, and putting them elsewhere
  would split the streams of the ecosystem over packages. Rejected: an io without an event loop for synchronous users
  of `Buffer` (a protobuf codec in FPM); async and time are pure PHP and cost them only files in `vendor/`.
- `Stream` is non-blocking, not a blocking adapter beside a non-blocking one: in a fiber a blocking read holds
  every other task. Sockets stay in thesis/net: TLS, addresses and half-close are theirs.
- Create the `Stream` mutex on the first write to avoid allocating it on read-only streams. It handles cancellation
  and hands the lock to the next writer in order. Compared with a flag and a channel, it took 683 ns instead of
  433 ns per 64-byte write to /dev/null with one writer and 1737 ns instead of 1895 ns with two writers
  (medians of nine runs on PHP 8.6.0 aarch64 without OPcache). We accept the cost for one writer to keep
  the queue and handover logic in one place.
- No zlib streams and no in-memory pipe until HTTP needs them (`Content-Encoding`, a request body that the parser
  writes and the handler reads). Nobody else does: WebSocket permessage-deflate is raw deflate per message
  on `deflate_add()`, MongoDB compresses whole messages, protocol tests use `Socket::pair()` of thesis/net,
  values between fibers go through `Channel` of thesis/async.
- stdio is functions with a `static` stream, typed `Reader&Closer` and `Writer&Closer`: its class is internal.
  Open it with `??=` after declaring the static variable. PHPStan 2.4.0 misses throws from a static initializer
  and reports the public `@throws` for a failed open as unused.
  Rejected: constants (`const STDOUT = new Stream(...)`):
  a constant initializer cannot call `fopen()` for a duplicate, it runs when its file loads (for every process
  that loads it), and constants are not autoloaded.
- Rejected for stdio: a descriptor non-blocking for the whole run, restored at shutdown (amphp, Node.js):
  others sharing it fail meanwhile. Reopening it for a description of our own (as libuv does for a terminal):
  `/proc/self/fd/N` reopens a pipe only on Linux, a file gets an offset of its own, a socket cannot be reopened.
- `Stream` has no chunk size: with the PHP read buffer off a read asks the descriptor for the length it is given.

## Tests

- Test standard-stream behavior on a `SharedStream` in the test process as well as through a child. Infection
  installs its mutant in the test process. A separately launched PHP interpreter loads the original source.
- `BufferFuzzTest` compares `Buffer` with the deliberately naive `ReferenceBuffer` on random sequences of operations.
  A new `Buffer` method gets a counterpart in `ReferenceBuffer` with a different algorithm and joins the fuzz test.
