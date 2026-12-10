<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Pacer;
use Thesis\Http\Server\Internal\Http1\ChunkedReader;
use Thesis\Http\Server\Internal\Http1\FixedLengthReader;
use Thesis\Http\Server\Internal\Http1\MalformedMessage;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\Reader;
use Thesis\Io\UnexpectedEof;
use Thesis\Net\Socket;
use Time\Duration;
use function Thesis\Async\now;
use function Thesis\Async\throwIfCancelled;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;
use const Thesis\Time\ZERO_DURATION;

/**
 * Applies the idle timeout to reads from the transport, including reads of chunk framing and trailers.
 *
 * @internal
 */
final class BodyInput extends ExclusiveReader
{
    private float $credit = 1.0;

    private ?Pacer $pacer = null;

    /**
     * @param non-negative-int $maxBodyBytes
     * @param ?positive-int $minBytesPerSecond
     */
    public function __construct(
        private readonly Buffer $buffer,
        private readonly Reader $input,
        private readonly Duration $idleTimeout,
        public readonly int $maxBodyBytes,
        private readonly ?int $minBytesPerSecond = null,
    ) {}

    /**
     * @param ?non-negative-int $length null for chunked framing
     */
    public function decode(?int $length): null|ChunkedReader|FixedLengthReader
    {
        return match ($length) {
            null => new ChunkedReader($this->buffer, $this),
            0 => null,
            default => new FixedLengthReader($this->buffer, $this, $length),
        };
    }

    protected function doRead(int $max): ?string
    {
        $rate = $this->minBytesPerSecond;

        if ($rate !== null) {
            $start = now();
            $timeout = min(sec(max(0.0, $this->credit)), $this->idleTimeout);

            try {
                $bytes = ioTimeoutOr($timeout, fn() => $this->input->read($max), default: false);
            } finally {
                $this->credit -= toSecFloat(now()->sub($start));
            }

            if ($bytes === false || $this->credit <= 0) {
                throw new MalformedMessage('The request body did not arrive in time.', Status::REQUEST_TIMEOUT);
            }

            if ($bytes !== null) {
                $this->credit = min(1.0, $this->credit + \strlen($bytes) / $rate);
            }

            return $bytes;
        }

        if ($this->input instanceof Socket && $this->idleTimeout > ZERO_DURATION) {
            throwIfCancelled();
            $pacer = $this->pacer ??= new Pacer(perTick: 2);

            if ($pacer->tryPace()) {
                try {
                    $bytes = $this->input->tryRead($max);
                } catch (UnexpectedEof) {
                    return null;
                }

                if ($bytes !== null) {
                    return $bytes;
                }
            }
        }

        $bytes = ioTimeoutOr($this->idleTimeout, fn() => $this->input->read($max), default: false);

        if ($bytes === false) {
            throw new MalformedMessage('The request body did not arrive in time.', Status::REQUEST_TIMEOUT);
        }

        return $bytes;
    }
}
