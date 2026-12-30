<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ElectLeadersResponse\ReplicaElectionResult;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class PartitionResult implements Encodable, Decodable
{
    /**
     * @param int $partitionId the partition id
     * @param int $errorCode the result error, or zero if there was no error
     * @param ?string $errorMessage the result message, or null if there was no error
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partitionId,
        public int $errorCode,
        public ?string $errorMessage,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 2;
        $writer->writeInt32($this->partitionId);
        $writer->writeInt16($this->errorCode);

        if ($flexible) {
            $writer->writeCompactNullableString($this->errorMessage);
        } else {
            $writer->writeNullableString($this->errorMessage);
        }

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 2;
        $partitionId = $reader->readInt32();
        $errorCode = $reader->readInt16();

        if ($flexible) {
            $errorMessage = $reader->readCompactNullableString();
        } else {
            $errorMessage = $reader->readNullableString();
        }

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($partitionId, $errorCode, $errorMessage, $unknownTags);
    }
}
