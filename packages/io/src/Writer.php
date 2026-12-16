<?php

declare(strict_types=1);

namespace Thesis\Io;

/**
 * @api
 */
interface Writer
{
    /**
     * `write()` writes all the given bytes, waiting (suspending the fiber) while they do not fit. An empty string
     * is a no-op.
     * A write that throws before sending any bytes leaves the writer as it was. A write that throws after sending
     * some bytes leaves the writer unusable because the receiver may have only part of a message.
     * A stream closes itself in that case. Bytes committed to a transport count as sent even if the peer has yet
     * to receive them, for example when TLS holds a record that can only be retried with the original bytes.
     * Only writers without message boundaries may continue after a partial write. Such writers document
     * that behavior, as `stdout()` does.
     *
     * A suspended write propagates cancellation from the implementation's event loop.
     *
     * @throws WriteFailed on a write error such as a broken pipe
     * @throws IoException on other I/O failures, including a local close before or during a non-empty write.
     *         {@see Stream} throws {@see StreamClosed}. A thesis/net socket throws `SocketClosed`.
     * @throws \Error if the implementation's event loop cancels the write
     */
    public function write(string $bytes): void;
}
