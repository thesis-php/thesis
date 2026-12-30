<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\Protocol;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Crc32;
use Thesis\Kafka\Exception\CompressionFailed;
use Thesis\Kafka\Exception\CorruptRecordBatch;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use Thesis\Kafka\Exception\UnexpectedEof;
use Thesis\Kafka\Exception\UnsupportedCodec;
use Thesis\Kafka\Exception\UnsupportedMessageFormat;
use Thesis\Kafka\Internal\Protocol\Record;
use Thesis\Kafka\Protocol\Generated\FetchResponse\FetchableTopicResponse\PartitionData\AbortedTransaction;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\RecordHeader;
use Thesis\Kafka\TopicPartition;

/**
 * @internal
 */
final readonly class RecordBatch
{
    /**
     * @param ?positive-int $maxDecompressedBytes
     */
    public function __construct(
        private Compressor\Registry $decompressors,
        private Crc32 $crc32c,
        private ?int $maxDecompressedBytes,
    ) {}

    /**
     * @param non-empty-string $blob
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param list<AbortedTransaction> $aborted
     * @return \Generator<int, Records>
     * @throws CorruptRecordBatch a batch has an invalid length, checksum or offset
     * @throws UnsupportedMessageFormat a batch used magic other than 2
     * @throws UnsupportedCodec a batch's codec has no decompressor
     * @throws UnexpectedEof
     * @throws CompressionFailed
     * @throws DecompressedSizeExceeded
     */
    public function decode(
        string $blob,
        string $topic,
        int $partition,
        array $aborted = [],
    ): \Generator {
        $reader = new Reader($blob);
        $transactions = $aborted === [] ? null : new AbortedTransactions($aborted);

        // Walk batch by batch. Each batch announces its own length, so
        // we know exactly how many bytes it occupies before reading it.
        while ($reader->remaining() >= Record::HEADER_SIZE) {
            $firstOffset = $reader->readInt64();
            $length = $reader->readInt32();

            // The length excludes the first offset and the length field itself.
            if ($length < Record::HEADER_SIZE - 8 - 4) {
                throw new CorruptRecordBatch("Invalid batch length {$length}.");
            }

            if ($reader->remaining() < $length) {
                // Truncated trailing batch — drop it. The broker re-sends
                // this batch whole when we next fetch from its offset.
                break;
            }

            yield $this->decodeRecords($reader, $firstOffset, $length, $topic, $partition, $transactions);
        }
    }

    /**
     * @param int<49, max> $length
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @throws CorruptRecordBatch
     * @throws UnsupportedMessageFormat
     * @throws UnsupportedCodec
     * @throws UnexpectedEof
     * @throws CompressionFailed
     * @throws DecompressedSizeExceeded
     */
    private function decodeRecords(
        Reader $reader,
        int $firstOffset,
        int $length,
        string $topic,
        int $partition,
        ?AbortedTransactions $transactions,
    ): Records {
        $partitionLeaderEpoch = $reader->readInt32();

        $magic = $reader->readInt8();

        if ($magic !== Record::MAGIC) {
            throw new UnsupportedMessageFormat("Invalid magic {$magic}, expected: 2.");
        }

        $expectedCrc = $reader->readInt32();

        // The length includes the leader epoch, magic and checksum. Only the bytes after those
        // fields belong to the CRC. Bound the reader to that payload before decoding any records.
        $crcPayload = $reader->read($length - 4 - 1 - 4);

        $actualCrc = $this->crc32c->compute($crcPayload);

        if ($actualCrc !== $expectedCrc) {
            throw new CorruptRecordBatch("Batch crc32 mismatch: expected {$expectedCrc}, got {$actualCrc}.");
        }

        $reader = new Reader($crcPayload);
        $attributes = Record\Attributes::fromInt($reader->readInt16());
        $lastOffsetDelta = $reader->readInt32();

        if ($firstOffset < 0 || $lastOffsetDelta < 0 || $firstOffset >= PHP_INT_MAX - $lastOffsetDelta) {
            throw new CorruptRecordBatch('Invalid batch offsets.');
        }

        $firstTimestamp = $reader->readInt64();

        $maxTimestamp = $reader->readInt64();
        $producerId = $reader->readInt64();
        $producerEpoch = $reader->readInt16();
        $baseSequence = $reader->readInt32();
        $recordCount = $reader->readInt32();

        $records = new Records(
            topic: $topic,
            partition: $partition,
            firstOffset: $firstOffset,
            length: $length,
            partitionLeaderEpoch: $partitionLeaderEpoch,
            attributes: $attributes,
            lastOffsetDelta: $lastOffsetDelta,
            firstTimestamp: $firstTimestamp,
            maxTimestamp: $maxTimestamp,
            producerId: $producerId,
            producerEpoch: $producerEpoch,
            baseSequence: $baseSequence,
        );

        if ($transactions?->contains($records, $reader, $recordCount) === true) {
            return $records;
        }

        if (!$attributes->isControlBatch && $recordCount > 0) {
            if ($attributes->compression !== Compressor\Codec::None || $this->maxDecompressedBytes !== null) {
                $bytes = $reader->read($reader->remaining());
                $decompressor = $this->decompressors->for($attributes->compression);

                try {
                    $reader = new Reader($decompressor->decompress($bytes, $this->maxDecompressedBytes));
                } catch (DecompressedSizeExceeded $error) {
                    throw new DecompressedSizeExceeded(
                        codec: $error->codec,
                        limit: $error->limit,
                        partition: new TopicPartition($topic, $partition),
                        firstOffset: $firstOffset,
                        nextOffset: $records->nextOffset,
                    );
                }
            }

            for ($i = 0; $i < $recordCount; ++$i) {
                $record = Record::decode($reader);

                if ($record->offsetDelta < 0 || $record->offsetDelta > $lastOffsetDelta) {
                    throw new CorruptRecordBatch('Record offset outside the batch.');
                }

                $records->add(new Consumer\Record(
                    topic: $records->topic,
                    partition: $records->partition,
                    offset: $firstOffset + $record->offsetDelta,
                    key: $record->key,
                    value: $record->value,
                    headers: array_map(
                        static fn(Record\Header $header) => new RecordHeader(
                            key: $header->key,
                            value: $header->value,
                        ),
                        $record->headers,
                    ),
                    timestamp: $attributes->timestampType === Consumer\TimestampType::LogAppendTime
                        ? $maxTimestamp
                        : $firstTimestamp + $record->timestampDelta,
                    leaderEpoch: $records->partitionLeaderEpoch,
                    producerId: $records->producerId,
                    producerEpoch: $records->producerEpoch,
                    timestampType: $attributes->timestampType,
                ));
            }
        }

        return $records;
    }
}
