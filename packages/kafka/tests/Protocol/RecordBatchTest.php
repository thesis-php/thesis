<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Kafka\Compressor;
use Thesis\Kafka\Consumer\Internal\Protocol\RecordBatch;
use Thesis\Kafka\Crc32;
use Thesis\Kafka\Exception\CorruptRecordBatch;
use Thesis\Kafka\Internal\Protocol\Record;

final readonly class RecordBatchTest
{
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
