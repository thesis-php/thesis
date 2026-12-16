<?php

declare(strict_types=1);

namespace Thesis\Io;

use Thesis\Io\Internal\SharedStream;
use function Thesis\Io\Internal\stdio;

/**
 * Closes the stream if it implements Closer. Other readers and writers have nothing to release here.
 *
 * @api
 */
function close(Reader|Writer|Closer $stream): void
{
    if ($stream instanceof Closer) {
        $stream->close();
    }
}

/**
 * The standard input of the process, the same object on every call. A read waits through the event loop
 * without making the descriptor non-blocking: it is shared with the shell and other processes.
 *
 * @api
 * @throws \RuntimeException if the standard stream cannot be opened
 */
function stdin(): Reader&Closer
{
    /** @var ?SharedStream $stream */
    static $stream = null;

    return $stream ??= stdio('php://stdin', 'r');
}

/**
 * The standard output of the process, the same object on every call. A write waits through the event loop
 * without making the descriptor non-blocking, so `echo` and the processes that share it keep working.
 * If a write is cancelled after sending some bytes, the stream stays open and the next write continues
 * after the bytes already sent.
 *
 * @api
 * @throws \RuntimeException if the standard stream cannot be opened
 */
function stdout(): Writer&Closer
{
    /** @var ?SharedStream $stream */
    static $stream = null;

    return $stream ??= stdio('php://stdout', 'w');
}

/**
 * Standard error follows the same rules as {@see stdout()}.
 *
 * @api
 * @throws \RuntimeException if the standard stream cannot be opened
 */
function stderr(): Writer&Closer
{
    /** @var ?SharedStream $stream */
    static $stream = null;

    return $stream ??= stdio('php://stderr', 'w');
}
