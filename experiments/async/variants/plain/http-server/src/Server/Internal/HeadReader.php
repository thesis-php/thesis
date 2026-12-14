<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Internal\Suspension;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Internal\Http1\RequestHead;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\Reader;
use Thesis\Io\UnexpectedEof;
use Thesis\Net\Socket;
use Thesis\Net\SocketClosed;
use function Thesis\Async\checkpoint;

/**
 * @internal
 */
final class HeadReader
{
    private const string END = "\r\n\r\n";

    private ?string $lastWire = null;

    private ?RequestHead $lastHead = null;

    /**
     * @param 'http'|'https' $scheme the scheme of the connection
     */
    public function __construct(
        private readonly Buffer $buffer,
        private readonly Reader $input,
        private readonly Config $config,
        private readonly string $scheme,
        private readonly ?SocketDeadlines $idle,
        private readonly bool $fromTrustedProxy = false,
    ) {}

    private ?int $idleKey = null;

    public private(set) ?Suspension $pending = null;

    /**
     * @param positive-int $max
     * @return non-empty-string|Suspension|null
     */
    private function readIdle(SocketDeadlines $idle, Socket $input, int $max): null|string|Suspension
    {
        $key = $this->idleKey ??= $idle->beginRead($input);
        $pending = $this->pending;
        $this->pending = null;

        try {
            $bytes = $input->readOrPark($max, $pending);

            if ($bytes instanceof Suspension) {
                $this->pending = $bytes;
            }

            return $bytes;
        } catch (SocketClosed $error) {
            if ($idle->expired($key)) {
                return null;
            }

            throw $error;
        } finally {
            if ($this->pending === null) {
                $idle->endRead($key);
                $this->idleKey = null;
            }
        }
    }

    /**
     * @return ($canPark is true ? RequestHead|Suspension|null : RequestHead|null)
     */
    public function read(bool $isKeepAlive, bool $canPark = false): null|RequestHead|Suspension
    {
        // The socket idle read yields before reading. Other paths may already have the whole head buffered.
        if (!$isKeepAlive || $this->buffer->count() !== 0 || $this->idle === null || !$this->input instanceof Socket) {
            checkpoint();
        }

        try {
            if ($isKeepAlive && $this->buffer->count() === 0) {
                // An empty buffer has no readable bytes. Drain releases the storage of the previous request.
                // @infection-ignore MethodCallRemoval
                $this->buffer->drain();
                // Once a byte arrives, the entire remainder shares one deadline.
                $max = min(16 * 1024, $this->config->maxHeadBytes);
                $first = $this->idle !== null && $this->input instanceof Socket
                    ? ($canPark ? $this->readIdle($this->idle, $this->input, $max) : $this->idle->read($this->input, $max))
                    : ioTimeoutOr($this->config->idleTimeout, fn() => $this->input->read($max));

                if ($first === null || $first instanceof Suspension) {
                    return $first;
                }

                // The delimiter is part of the match. Everything after it belongs to the body or the next request.
                $lastWire = $this->lastWire;

                if ($lastWire !== null && str_starts_with($first, $lastWire)) {
                    \assert($this->lastHead !== null);
                    $this->buffer->write(substr($first, \strlen($lastWire)));

                    return $this->lastHead;
                }

                $this->buffer->write($first);
            }

            $bytes = $this->buffer->readUntil(self::END);

            if ($bytes !== null) {
                if (\strlen($bytes) + \strlen(self::END) > $this->config->maxHeadBytes) {
                    throw new \OverflowException();
                }

                return $this->parse($bytes);
            }

            $filled = ioTimeoutOr($this->config->headTimeout, function () {
                $this->buffer->fillUntil($this->input, self::END, $this->config->maxHeadBytes);

                return $this->buffer;
            });

            if ($filled === null) {
                throw new MalformedMessage('The request head did not arrive in time.', Status::REQUEST_TIMEOUT);
            }
        } catch (UnexpectedEof) {
            if ($this->buffer->count() === 0) {
                return null;
            }

            throw new MalformedMessage('The connection ended in a request head.');
        } catch (\OverflowException) {
            $prefix = $bytes ?? $this->buffer->drain();

            if (strcspn($prefix, " \r\n") >= $this->config->maxHeadBytes) {
                throw new MalformedMessage('The request method exceeds the request head limit.', Status::NOT_IMPLEMENTED);
            }

            throw new MalformedMessage(
                message: \sprintf('The request head exceeds %d bytes.', $this->config->maxHeadBytes),
                status: Status::REQUEST_HEADER_FIELDS_TOO_LARGE,
            );
        }

        $bytes = $this->buffer->readUntil(self::END);
        \assert($bytes !== null);

        return $this->parse($bytes);
    }

    private function parse(string $bytes): RequestHead
    {
        if (\strlen($bytes) > 1024) {
            $this->lastWire = null;
            $this->lastHead = null;

            return RequestHead::parse($bytes, $this->scheme, fromTrustedProxy: $this->fromTrustedProxy);
        }

        $wire = $bytes . self::END;

        if ($wire === $this->lastWire) {
            \assert($this->lastHead !== null);

            return $this->lastHead;
        }

        $head = RequestHead::parse($bytes, $this->scheme, fromTrustedProxy: $this->fromTrustedProxy);
        $this->lastWire = $wire;
        $this->lastHead = $head;

        return $head;
    }
}
