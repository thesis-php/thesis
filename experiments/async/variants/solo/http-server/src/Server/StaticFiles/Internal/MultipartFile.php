<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

/**
 * @implements \IteratorAggregate<int, string>
 * @internal
 */
final readonly class MultipartFile implements \IteratorAggregate
{
    /**
     * @param list<array{int, int}> $ranges
     */
    public function __construct(
        private FileVersion $version,
        private array $ranges,
        private string $boundary,
        private string $type,
    ) {}

    public function getIterator(): \Traversable
    {
        foreach ($this->ranges as [$first, $last]) {
            yield "--{$this->boundary}\r\nContent-Type: {$this->type}\r\nContent-Range: bytes {$first}-{$last}/{$this->version->file->size}\r\n\r\n";

            /** @var positive-int */
            $length = $last - $first + 1;

            $part = $this->version->slice($first, $length);

            // Other read sizes split the same bytes into legal body chunks.
            while (($chunk = $part->read(/* @infection-ignore DecrementInteger, IncrementInteger */ 8192)) !== null) {
                yield $chunk;
            }

            yield "\r\n";
        }

        yield "--{$this->boundary}--\r\n";
    }
}
