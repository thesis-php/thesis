<?php

declare(strict_types=1);

namespace Thesis\Io\Internal;

use Thesis\Async\Mutex;
use Thesis\Async\Pacer;
use Thesis\Async\StreamWatcher;
use Thesis\Io\Closer;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use Thesis\Io\WriteFailed;
use Thesis\Io\Writer;

/**
 * Standard streams use descriptors whose open file descriptions are shared with other processes.
 * `O_NONBLOCK` belongs to the description, so it would reach the shell, the jobs of the same terminal and
 * the children that inherit it, and they would get `EAGAIN`. So the mode is never touched: a read or a write
 * happens only once `stream_select()` says that it will not block, and a wait goes through the event loop.
 *
 * A read or a write that the select allowed may still block briefly: another process may take the bytes
 * or the room in between. A write passes at most {@see PIPE_BUF} bytes per call, the size a pipe that is
 * reported writable on Linux has room for.
 *
 * A write that fails or is cancelled after sending some bytes leaves the stream open. Standard streams
 * have no message boundaries. Closing the stream would leave the process without its standard output.
 *
 * @internal
 */
final class SharedStream extends ExclusiveReader implements Writer, Closer
{
    private const int PIPE_BUF = 4096;

    /**
     * fread() allocates its whole length up front, so one read is bounded whatever the caller asks for.
     */
    private const int MAX_READ = 1024 * 1024;

    /**
     * Opens a duplicate of a standard descriptor. Closing it leaves the original open.
     *
     * @param 'php://stdin'|'php://stdout'|'php://stderr' $path
     * @throws \RuntimeException if the descriptor cannot be opened
     */
    public static function open(string $path, string $mode): self
    {
        error_clear_last();
        $resource = @fopen($path, $mode);

        if ($resource === false) {
            throw new \RuntimeException(\sprintf('Failed to open %s: %s', $path, lastError('unknown error')));
        }

        return new self($resource);
    }

    public bool $isClosed {
        get => $this->stream === null;
    }

    /**
     * @var ?resource
     */
    private mixed $stream;

    private readonly StreamWatcher $watcher;

    private readonly Pacer $pacer;

    private readonly Mutex $writeMutex;

    /**
     * @param resource $stream blocking, and it stays so
     */
    public function __construct(mixed $stream)
    {
        // A read goes straight to the descriptor: the select sees no bytes left in a PHP buffer.
        @stream_set_read_buffer($stream, 0);

        $this->stream = $stream;
        $this->watcher = new StreamWatcher($stream);
        $this->pacer = new Pacer(perTick: 16);
        $this->writeMutex = new Mutex();
    }

    protected function doRead(int $max): ?string
    {
        $this->pacer->pace();

        while (true) {
            $stream = $this->stream ?? throw new StreamClosed('The stream is closed.');

            if (!self::ready($stream, write: false)) {
                if (!$this->watcher->awaitReadable()) {
                    throw new StreamClosed('The stream was closed while reading.');
                }

                continue;
            }

            error_clear_last();
            $bytes = @fread($stream, min($max, self::MAX_READ));

            if ($bytes === false) {
                throw new ReadFailed(lastError('Failed to read from the stream.'));
            }

            if ($bytes !== '') {
                return $bytes;
            }

            if (feof($stream)) {
                return null;
            }
        }
    }

    public function write(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        $this->pacer->pace();
        // The local permit releases at scope exit. Mutex only wakes the next writer.
        $lock = $this->writeMutex->acquire();
        $length = \strlen($bytes);

        $written = 0;

        while ($written < $length) {
            $stream = $this->stream ?? throw new StreamClosed('The stream was closed while writing.');

            if (!self::ready($stream, write: true)) {
                if (!$this->watcher->awaitWritable()) {
                    throw new StreamClosed('The stream was closed while writing.');
                }

                continue;
            }

            error_clear_last();
            $sent = @fwrite($stream, substr($bytes, $written, self::PIPE_BUF));

            if ($sent === false) {
                throw new WriteFailed(lastError('Failed to write to the stream.'));
            }

            $written += $sent;
        }
    }

    public function close(): void
    {
        $stream = $this->stream;

        if ($stream === null) {
            return;
        }

        $this->stream = null;
        $this->watcher->close();
        @fclose($stream);
    }

    /**
     * Whether a read or a write would not block. A stream without a descriptor cannot be selected:
     * the call itself reports what is wrong with it then.
     *
     * @param resource $stream
     */
    private static function ready(mixed $stream, bool $write): bool
    {
        $read = $write ? [] : [$stream];
        $writes = $write ? [$stream] : [];
        $except = [];

        return @stream_select($read, $writes, $except, 0) !== 0;
    }
}
