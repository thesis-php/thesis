<?php

declare(strict_types=1);

namespace Thesis\Kafka\Benchmarks;

use Tally\Attribute\DataProvider;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;
use Thesis\Kafka\Compressor;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Crc32;
use Thesis\Kafka\Producer\Internal\Protocol\RecordBatch;
use Thesis\Kafka\Producer\Record;

#[Warmup(1)]
final class RecordBatchBench
{
    /**
     * @return iterable<string, array{positive-int}>
     */
    public static function sizes(): iterable
    {
        foreach ([256, 1024, 4096] as $count) {
            yield "records-{$count}" => [$count];
        }
    }

    /**
     * @return iterable<string, array{positive-int, non-empty-string}>
     */
    public static function batches(): iterable
    {
        foreach (self::sizes() as $name => [$count]) {
            yield $name => [$count, self::encode($count)];
        }
    }

    /**
     * @param positive-int $count
     */
    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchEncode(int $count): void
    {
        self::encode($count);
    }

    /**
     * @param non-empty-string $bytes
     */
    #[DataProvider('batches')]
    #[Linear('count')]
    public function benchDecode(int $count, string $bytes): void
    {
        $decoder = new Consumer\Internal\Protocol\RecordBatch(new Compressor\Registry(), new Crc32\Native(), null);

        foreach ($decoder->decode($bytes, 'events', 0) as $batch) {
            \assert(\count($batch->records) === $count);
        }
    }

    /**
     * @param positive-int $count
     * @return non-empty-string
     */
    private static function encode(int $count): string
    {
        $batch = new RecordBatch(Compressor\None::Compressor);
        $record = new Record(str_repeat('x', 120), timestamp: 1);

        for ($i = 0; $i < $count; ++$i) {
            $batch->append($record, RecordBatch::recordOverhead($record));
        }

        return $batch->encode();
    }
}
