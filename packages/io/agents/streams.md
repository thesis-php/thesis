# PHP streams and standard I/O

## Reads and writes

- `Stream` and `SharedStream` hold the `isReading` flag for the whole `read()`, including `pace()`.
  They reject an overlapping read with `ConcurrentRead` even when bytes have arrived for the pending read.
  Otherwise an overlapping read could take those bytes and leave the pending read waiting.
- Limit each `fread()` to 1 MiB (`MAX_READ`), as in [thesis/net's `Socket`](../../net/agents/socket.md).
  PHP allocates the whole length before reading. An unchecked length from a header could cost that much memory
  before a byte arrives.
- Use one pacer per stream for reads and writes. Files, `/dev/null` and fast peers may never make them wait.
  Yield after 16 operations in a tick to let the event loop run. Yield before the next operation so cancellation
  leaves the stream untouched.
- `Stream` reads first and waits only on an empty read. Regular files and `php://memory` never have to wait,
  and the event loop cannot watch them (`Io\Poll` rejects a file). Disable PHP read buffering for the same reason.
  With buffering off, `Stream` needs no chunk size. It asks the descriptor for the requested length up to `MAX_READ`.
- Both `Stream` and `Socket` close the `StreamWatcher` before `fclose()`.
  Both take the write mutex before pacing or calling a stream wrapper, which can suspend
  inside `fwrite()`. Keep the lock until the write finishes, including cleanup after a partial write.
- Keep only a non-blocking `Stream` adapter. A blocking read in a fiber holds every other task.
  Sockets stay in thesis/net because they have TLS, addresses and half-close.
- Create the `Stream` mutex on the first write to avoid allocating it on read-only streams. It handles cancellation
  and hands the lock to the next writer in order. Compared with a flag and a channel, it took 683 ns instead of
  433 ns per 64-byte write to /dev/null with one writer and 1737 ns instead of 1895 ns with two writers
  (medians of nine runs on PHP 8.6.0 aarch64 without OPcache). We accept the cost for one writer to keep
  the queue and handover logic in one place.

## Standard streams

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
- stdio is functions with a `static` stream, typed `Reader&Closer` and `Writer&Closer`: its class is internal.
  Open it with `??=` after declaring the static variable. PHPStan 2.4.0 misses throws from a static initializer
  and reports the public `@throws` for a failed open as unused.
  Rejected: constants (`const STDOUT = new Stream(...)`):
  a constant initializer cannot call `fopen()` for a duplicate, it runs when its file loads (for every process
  that loads it), and constants are not autoloaded.
- Rejected for stdio: a descriptor non-blocking for the whole run, restored at shutdown (amphp, Node.js):
  others sharing it fail meanwhile. Reopening it for a description of our own (as libuv does for a terminal):
  `/proc/self/fd/N` reopens a pipe only on Linux, a file gets an offset of its own, a socket cannot be reopened.
- Test standard-stream behavior on a `SharedStream` in the test process as well as through a child. Infection
  installs its mutant in the test process. A separately launched PHP interpreter loads the original source.
