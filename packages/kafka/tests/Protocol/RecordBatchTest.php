<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Kafka\Compressor;
use Thesis\Kafka\Consumer\Internal\Protocol\RecordBatch;
use Thesis\Kafka\Crc32;
use Thesis\Kafka\Exception\CorruptRecordBatch;
use Thesis\Kafka\Internal\Protocol\Record;
use Thesis\Kafka\Protocol\Generated\FetchResponse\FetchableTopicResponse\PartitionData\AbortedTransaction;

final readonly class RecordBatchTest
{
    #[Test]
    public function dropsAbortedBatchesBeforeDecompressionAndStopsAtTheMarker(): void
    {
        $decoder = new RecordBatch(new Compressor\Registry(), new Crc32\Native(), 32);
        $bytes = self::batch(5, str_repeat('x', 100))
            . self::batch(6, 'abort', control: true)
            . self::batch(7, 'visible')
            . self::batch(8, 'hidden');

        $batches = iterator_to_array($decoder->decode($bytes, 'events', 0, [
            new AbortedTransaction(42, 8),
            new AbortedTransaction(42, 3),
        ]));
        Assert::same(array_column($batches, 'nextOffset'), [6, 7, 8, 9]);
        Assert::same(array_column(array_merge(...array_column($batches, 'records')), 'value'), ['visible']);
    }

    /**
     * @return non-empty-string
     */
    private static function batch(int $offset, string $value, bool $control = false): string
    {
        $payload = new Writer();
        $payload->writeInt16(new Record\Attributes(isTransactional: true, isControlBatch: $control)->toInt());
        $payload->writeInt32(0);
        $payload->writeInt64(0);
        $payload->writeInt64(0);
        $payload->writeInt64(42);
        $payload->writeInt16(0);
        $payload->writeInt32(0);
        $payload->writeInt32(1);
        new Record(0, 0, $control ? pack('nn', 0, 0) : null, $value)->encode($payload);
        $bytes = (string) $payload;
        \assert($bytes !== '');
        $crc = new Crc32\Native()->compute($bytes);

        return pack('JNNcN', $offset, 4 + 1 + 4 + \strlen($bytes), -1, Record::MAGIC, $crc) . $bytes;
    }

    #[Test]
    #[DataSet([-1])]
    #[DataSet([1])]
    public function rejectsRecordOutsideBatchOffsets(int $delta): void
    {
        $payload = new Writer();
        $payload->writeInt16(0);
        $payload->writeInt32(0); // Last offset delta of a single-record batch.
        $payload->writeInt64(0);
        $payload->writeInt64(0);
        $payload->writeInt64(-1);
        $payload->writeInt16(-1);
        $payload->writeInt32(0);
        $payload->writeInt32(1);
        new Record(timestampDelta: 0, offsetDelta: $delta, key: null, value: 'x')->encode($payload);

        $crc = new Crc32\Native();
        $bytes = (string) $payload;
        \assert($bytes !== '');
        $header = pack('JNNcN', 5, 4 + 1 + 4 + \strlen($bytes), -1, Record::MAGIC, $crc->compute($bytes));
        $decoder = new RecordBatch(new Compressor\Registry(), $crc, null);

        Expect::exception(CorruptRecordBatch::class);
        $decoder->decode($header . $bytes, 'events', 0)->current();
    }
}
