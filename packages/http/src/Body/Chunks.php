<?php

declare(strict_types=1);

namespace Thesis\Http\Body;

use Thesis\Async\Cancelled;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * Streams string chunks as the reader requests them.
 *
 * @api
 *
 * @phpstan-type ChunkGenerator = \Generator<mixed, string, mixed, void|Headers>
 */
final class Chunks extends ExclusiveReader implements BodyReader
{
    public ?int $size {
        get => null;
    }

    public bool $isBuffered {
        get => false;
    }

    public readonly bool $mayHaveTrailers;

    /**
     * @var ?ChunkGenerator
     */
    private ?\Generator $chunks;

    private ?Headers $trailers;

    private int $offset = 0;

    private bool $advance = false;

    /**
     * A factory runs now and propagates its exception. Iteration starts on the first read.
     * If iteration fails, the reader closes and throws ReadFailed with the cause. Cancellation propagates.
     *
     * @param iterable<string>|ChunkGenerator|\Closure(): ChunkGenerator $chunks
     * @param-immediately-invoked-callable $chunks
     */
    public function __construct(iterable|\Generator|\Closure $chunks)
    {
        $this->chunks = match (true) {
            $chunks instanceof \Generator => $chunks,
            is_iterable($chunks) => self::generate($chunks),
            default => $chunks(),
        };
        $this->mayHaveTrailers = $chunks instanceof \Generator || $chunks instanceof \Closure;
        $this->trailers = $this->mayHaveTrailers ? null : EMPTY_HEADERS;
    }

    /**
     * @param iterable<string> $chunks
     * @return \Generator<mixed, string, mixed, void>
     */
    private static function generate(iterable $chunks): \Generator
    {
        yield from $chunks;
    }

    protected function doRead(int $max): ?string
    {
        $chunks = $this->chunks ?? throw new StreamClosed('The iterable body is closed.');

        do {
            try {
                if ($this->advance) {
                    $chunks->next();
                }

                $chunk = $chunks->current();
            } catch (Cancelled $error) {
                $this->close();

                throw $error;
            } catch (\Throwable $error) {
                $this->close();

                throw new ReadFailed('Failed to read an iterable body chunk.', previous: $error);
            }

            // @phpstan-ignore identical.alwaysFalse (Another fiber can close the body while the generator waits.)
            if ($this->chunks === null) {
                throw new StreamClosed('The iterable body is closed.');
            }

            if (!$chunks->valid()) {
                // Repeated EOF reads would retrieve the same generator return value.
                // @infection-ignore AssignCoalesce
                $this->trailers ??= $chunks->getReturn() ?? EMPTY_HEADERS;

                return null;
            }

            $bytes = substr($chunk, $this->offset, $max);
            $this->offset += \strlen($bytes);
            $this->advance = $this->offset === \strlen($chunk);

            if ($this->advance) {
                $this->offset = 0;
            }
        } while ($bytes === '');

        return $bytes;
    }

    public function trailers(): Headers
    {
        return $this->trailers ?? throw new \LogicException('The iterable body trailers are still pending.');
    }

    public function close(): void
    {
        $this->chunks = null;
    }

    private function __clone() {}
}
