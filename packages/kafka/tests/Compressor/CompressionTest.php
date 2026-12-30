<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\CompressionFailed;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use function Thesis\Kafka\thrown;

final readonly class CompressionTest
{
    /**
     * @return array<string, array{Compressor}>
     */
    public static function codecs(): array
    {
        return ['none' => [None::Compressor], ...\Thesis\Kafka\CompressionTest::codecs()];
    }

    #[Test]
    #[DataProvider([self::class, 'codecs'])]
    public function acceptsExactlyTheLimit(Compressor $codec): void
    {
        $value = str_repeat('abc', 128 * 1024);
        $compressed = $codec->compress($value);
        $length = 3 * 128 * 1024;
        Assert::same($codec->decompress($compressed, $length), $value);
        $error = thrown(static fn() => $codec->decompress($compressed, $length - 1));
        Assert::instanceOf($error, DecompressedSizeExceeded::class);
        Assert::same($error->codec, $codec->codec());
        Assert::same($error->limit, $length - 1);
    }

    #[Test]
    public function xerialLimitCoversAllBlocks(): void
    {
        $codec = new Snappy();
        $block = $codec->compress('abc');
        $data = "\x82SNAPPY\0" . pack('NN', 1, 1) . str_repeat(pack('N', \strlen($block)) . $block, 2);

        Assert::same($codec->decompress($data, 6), 'abcabc');
        Assert::instanceOf(thrown(static fn() => $codec->decompress($data, 5)), DecompressedSizeExceeded::class);
        Assert::instanceOf(thrown(static fn() => $codec->decompress($data . 'x')), CompressionFailed::class);
    }

    #[Test]
    public function truncatedStreamsFailEvenWithinTheLimit(): void
    {
        foreach ([new Gzip(), new Zstd()] as $codec) {
            $data = $codec->compress(str_repeat('x', 256 * 1024));
            $truncated = substr($data, 0, -1);
            \assert($truncated !== '');
            $error = thrown(static fn() => $codec->decompress($truncated, 512 * 1024));
            Assert::instanceOf($error, CompressionFailed::class);
        }
    }

    #[Test]
    public function gzipChecksTheLimitAcrossInputChunks(): void
    {
        $codec = new Gzip();
        $value = random_bytes(8192);
        $data = $codec->compress($value);
        Assert::same($codec->decompress($data, 8192), $value);
        Assert::instanceOf(thrown(static fn() => $codec->decompress($data, 8191)), DecompressedSizeExceeded::class);
    }

    #[Test]
    public function extensionFailure(): void
    {
        foreach ([compress(...), decompress(...)] as $run) {
            Assert::instanceOf(thrown(static fn() => $run(static fn() => false, 'x')), CompressionFailed::class);
            Assert::instanceOf(thrown(static fn() => $run(static fn() => '', 'x')), CompressionFailed::class);
            Assert::instanceOf(thrown(static fn() => $run(gzdecode(...), 'x')), CompressionFailed::class);
        }
    }
}
