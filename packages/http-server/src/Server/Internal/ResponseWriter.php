<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Psr\Clock\ClockInterface;
use Thesis\Http\Body\File;
use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use Thesis\Http\Internal\Http1\Framing;
use Thesis\Http\Method;
use Thesis\Http\Server\Internal\Http1\RequestHead;
use Thesis\Http\Server\Internal\Http1\ResponseHead;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;
use Thesis\Io\Closer;
use Thesis\Io\ReadFailed;
use Thesis\Io\WriteFailed;
use Thesis\Io\Writer;
use Thesis\Net\Socket;
use Thesis\Time\WallClock;
use Time\Duration;
use function Thesis\Http\Internal\Http1\encodeChunk;
use function Thesis\Http\Internal\Http1\encodeLastChunk;
use const Thesis\Http\EMPTY_BODY;

/**
 * @internal
 */
final class ResponseWriter implements Writer, Closer
{
    /**
     * @var ?array{ResponseHead, string}
     */
    private ?array $lastResponseHead = null;

    private ?int $lastResponseTimestamp = null;

    public function __construct(
        private readonly Writer $output,
        private readonly Duration $timeout,
        private readonly ?SocketDeadlines $deadlines,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @return array{ResponseHead, string}
     */
    public function encodeHead(Response $response, BodyReader $body, RequestHead $request, bool $isPersistent): array
    {
        $now = $this->timestamp();
        $ordinary = $request->method !== Method::HEAD && $request->method !== Method::CONNECT;

        if ($this->lastResponseHead !== null && $ordinary && $body instanceof InMemory) {
            $cached = $this->lastResponseHead;
            $head = $cached[0];

            if ($this->lastResponseTimestamp === $now
                && $response->status === $head->status
                && $body->size === $head->length && $request->version === $head->version
                && ($isPersistent && $request->isPersistent) === $head->isPersistent
                && ($response->headers === $head->headers || $response->headers->toArray() === $head->headers->toArray())
                && !$body->mayHaveTrailers) {
                return $cached;
            }
        }

        if ($request->method === Method::HEAD && $response->status >= 200
            && $response->status !== Status::NO_CONTENT && $response->status !== Status::NOT_MODIFIED) {
            $size = $body->size;

            if ($size !== null && $size > 0 && !$response->headers->has('content-length')) {
                $response = $response->withHeader('content-length', (string) $size);
            }

            if ($response->headers->has('trailer')) {
                $response = $response->withoutHeader('trailer');
            }

            $body = EMPTY_BODY;
        }

        $head = ResponseHead::of($response, $request, $body, $isPersistent);
        $result = [$head, $head->toString($now)];

        if ($ordinary && $head->framing === Framing::Length && \strlen($result[1]) <= 1024) {
            $this->lastResponseHead = $result;
            $this->lastResponseTimestamp = $now;
        }

        return $result;
    }

    /**
     * @param int<400, 599> $status
     */
    public function writeRejectedHead(int $status): void
    {
        $reply = ResponseHead::forInvalidRequest($status);
        $this->write($reply->toString($this->timestamp()));
    }

    public function writeResponse(
        BodyReader $body,
        ResponseHead $head,
        string $bytes,
        ?string $first = null,
        bool $buffered = false,
    ): void {
        $remaining = $head->length;

        if ($remaining === 0) {
            $this->write($bytes);

            return;
        }

        $shortLength = $remaining !== null && $remaining <= 16 * 1024;
        $shortChunk = $head->framing === Framing::Chunked && \strlen($bytes) <= 8192
            && ($first === null || \strlen($first) <= 8192);
        $ready = $first !== null || $buffered || ($shortLength && $body->isBuffered);

        if ($ready && ($shortLength || $shortChunk)) {
            try {
                $chunk = $first ?? self::readBody($body, $remaining, max: $remaining ?? 8192);
                $first = null;
            } catch (\Throwable $error) {
                $this->write($bytes);

                throw $error;
            }

            if ($remaining !== null) {
                $bytes .= $chunk;
                $remaining -= \strlen($chunk);
            } elseif ($chunk === '') {
                $remaining = 0;
            } else {
                $bytes .= encodeChunk($chunk);
            }
        }

        $this->write($bytes);

        while ($remaining === null || $remaining > 0) {
            $bytes = $first ?? self::readBody($body, $remaining);
            $first = null;

            if ($bytes === '') {
                break;
            }

            $this->write($head->framing === Framing::Chunked ? encodeChunk($bytes) : $bytes);

            if ($remaining !== null) {
                $remaining -= \strlen($bytes);
            }
        }

        if ($head->framing === Framing::Chunked) {
            $this->write(encodeLastChunk($body->trailers()));
        }
    }

    /**
     * @param ?positive-int $remaining
     * @param ?positive-int $max
     */
    public static function readBody(BodyReader $body, ?int $remaining, ?int $max = null): string
    {
        $max ??= match (true) {
            $body->isBuffered => 64 * 1024,
            $body instanceof File => 16 * 1024,
            default => 8192,
        };
        $bytes = $body->read(min($max, $remaining ?? $max));

        if ($bytes === null && $remaining !== null) {
            throw new ReadFailed('The response body ended before its declared length.');
        }

        return $bytes ?? '';
    }

    public function write(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        if ($this->deadlines !== null && $this->output instanceof Socket) {
            $this->deadlines->write($this->output, $bytes);

            return;
        }

        $written = ioTimeoutOr(
            limit: $this->timeout,
            body: function () use ($bytes) {
                if ($this->output instanceof Socket) {
                    // A cancelled write() can close the socket before we can discard queued output.
                    do {
                        $sent = $this->output->writeSome($bytes);
                        $bytes = substr($bytes, $sent);
                    } while ($bytes !== '');
                } else {
                    $this->output->write($bytes);
                }

                return true;
            },
            default: false,
        );

        if (!$written) {
            if ($this->output instanceof Socket) {
                $this->output->abort();
            }

            throw new WriteFailed('The response write did not complete in time.');
        }
    }

    public function close(): void
    {
        if ($this->output instanceof Closer) {
            $this->output->close();
        }
    }

    private function timestamp(): int
    {
        return $this->clock instanceof WallClock ? time() : $this->clock->now()->getTimestamp();
    }
}
