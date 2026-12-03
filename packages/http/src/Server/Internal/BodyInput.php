<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\AsyncX\Pacer;
use Thesis\Http\Server\Internal\Http1\ChunkedReader;
use Thesis\Http\Server\Internal\Http1\FixedLengthReader;
use Thesis\Http\Server\Internal\Http1\MalformedMessage;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\Reader;
use Thesis\Io\UnexpectedEof;
use Thesis\Net\Socket;
use Time\Duration;
use function Thesis\AsyncX\throwIfCancelled;
use const Thesis\Time\ZERO_DURATION;

/**
 * Applies the idle timeout to reads from the transport, including reads of chunk framing and trailers.
 *
 * @internal
 */
final class BodyInput implements Reader
{
    private ?Pacer $pacer = null;

    /**
     * @param non-negative-int $maxBodyBytes
     */
    public function __construct(
        private readonly Buffer $buffer,
        private readonly Reader $input,
        private readonly Duration $idleTimeout,
        public readonly int $maxBodyBytes,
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

    public function read(int $max): ?string
    {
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
