<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\UnsupportedCodec;

/**
 * @api
 * @template-implements \IteratorAggregate<array-key, Compressor>
 */
final readonly class Registry implements
    \IteratorAggregate,
    \Countable
{
    /**
     * @var \SplObjectStorage<Codec, Compressor>
     */
    private \SplObjectStorage $codecs;

    /**
     * @param list<Compressor> $compressors
     */
    public function __construct(
        private array $compressors = [],
    ) {
        $this->codecs = new \SplObjectStorage();

        foreach ($compressors as $compressor) {
            $this->codecs->offsetSet($compressor->codec(), $compressor);
        }
    }

    public static function available(): self
    {
        $compressors = [];

        if (Snappy::isSupported()) {
            $compressors[] = new Snappy();
        }

        if (Zstd::isSupported()) {
            $compressors[] = new Zstd();
        }

        if (Lz4::isSupported()) {
            $compressors[] = new Lz4();
        }

        if (Gzip::isSupported()) {
            $compressors[] = new Gzip();
        }

        return new self($compressors);
    }

    /**
     * @no-named-arguments
     */
    public function add(Compressor ...$compressors): self
    {
        return new self([
            ...$this->compressors,
            ...$compressors,
        ]);
    }

    /**
     * @throws UnsupportedCodec if no compressor of the codec is registered
     */
    public function for(Codec $codec): Compressor
    {
        if ($codec === Codec::None) {
            return None::Compressor;
        }

        return $this->codecs[$codec]
            ?? throw new UnsupportedCodec($codec);
    }

    public function getIterator(): \Traversable
    {
        yield from $this->compressors;
    }

    public function count(): int
    {
        return \count($this->compressors);
    }
}
