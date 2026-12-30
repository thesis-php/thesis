<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ShareFetchResponse\ShareFetchableTopicResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class PartitionData implements Encodable, Decodable
{
    /**
     * @param int $partitionIndex the partition index
     * @param int $errorCode the fetch error code, or 0 if there was no fetch error
     * @param ?string $errorMessage the fetch error message, or null if there was no fetch error
     * @param int $acknowledgeErrorCode the acknowledge error code, or 0 if there was no acknowledge error
     * @param ?string $acknowledgeErrorMessage the acknowledge error message, or null if there was no acknowledge error
     * @param PartitionData\LeaderIdAndEpoch $currentLeader the current leader of the partition
     * @param ?string $records the record data
     * @param list<PartitionData\AcquiredRecords> $acquiredRecords the acquired records
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partitionIndex,
        public int $errorCode,
        public ?string $errorMessage,
        public int $acknowledgeErrorCode,
        public ?string $acknowledgeErrorMessage,
        public PartitionData\LeaderIdAndEpoch $currentLeader,
        public ?string $records,
        public array $acquiredRecords,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->partitionIndex);
        $writer->writeInt16($this->errorCode);
        $writer->writeCompactNullableString($this->errorMessage);
        $writer->writeInt16($this->acknowledgeErrorCode);
        $writer->writeCompactNullableString($this->acknowledgeErrorMessage);
        $this->currentLeader->encode($writer, $version);

        if ($version <= 0) {
            $writer->writeCompactNullableBytes($this->records);
        } else {
            if ($this->records === null) {
                throw new \UnexpectedValueException("Version {$version} requires field Records.");
            }
            $writer->writeCompactBytes($this->records);
        }
        $writer->writeCompactArrayLength(\count($this->acquiredRecords));

        foreach ($this->acquiredRecords as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $partitionIndex = $reader->readInt32();
        $errorCode = $reader->readInt16();
        $errorMessage = $reader->readCompactNullableString();
        $acknowledgeErrorCode = $reader->readInt16();
        $acknowledgeErrorMessage = $reader->readCompactNullableString();
        $currentLeader = PartitionData\LeaderIdAndEpoch::decode($reader, $version);

        if ($version <= 0) {
            $records = $reader->readCompactNullableBytes();
        } else {
            $records = $reader->readCompactBytes();
        }
        $acquiredRecordsCount = $reader->readCompactArrayLength();
        $acquiredRecords = [];

        for ($i = 0; $i < $acquiredRecordsCount; ++$i) {
            $item = PartitionData\AcquiredRecords::decode($reader, $version);
            $acquiredRecords[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self(
            partitionIndex: $partitionIndex,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            acknowledgeErrorCode: $acknowledgeErrorCode,
            acknowledgeErrorMessage: $acknowledgeErrorMessage,
            currentLeader: $currentLeader,
            records: $records,
            acquiredRecords: $acquiredRecords,
            unknownTags: $unknownTags,
        );
    }
}
