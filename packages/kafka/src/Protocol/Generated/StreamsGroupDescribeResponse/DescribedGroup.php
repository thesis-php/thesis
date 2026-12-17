<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\StreamsGroupDescribeResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class DescribedGroup implements Encodable, Decodable
{
    /**
     * @param int $errorCode the describe error, or 0 if there was no error
     * @param ?string $errorMessage the top-level error message, or null if there was no error
     * @param string $groupId the group ID string
     * @param string $groupState the group state string, or the empty string
     * @param int $groupEpoch the group epoch
     * @param int $assignmentEpoch the assignment epoch
     * @param ?DescribedGroup\Topology $topology The topology metadata currently initialized for the streams
     *     application. Can be null in case of a describe error.
     * @param list<DescribedGroup\Member> $members the members
     * @param int $authorizedOperations 32-bit bitfield to represent authorized operations for this group
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $errorCode,
        public ?string $errorMessage,
        public string $groupId,
        public string $groupState,
        public int $groupEpoch,
        public int $assignmentEpoch,
        public ?DescribedGroup\Topology $topology,
        public array $members,
        public int $authorizedOperations,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt16($this->errorCode);
        $writer->writeCompactNullableString($this->errorMessage);
        $writer->writeCompactString($this->groupId);
        $writer->writeCompactString($this->groupState);
        $writer->writeInt32($this->groupEpoch);
        $writer->writeInt32($this->assignmentEpoch);
        $writer->writeInt8($this->topology === null ? -1 : 1);
        $this->topology?->encode($writer, $version);
        $writer->writeCompactArrayLength(\count($this->members));

        foreach ($this->members as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeInt32($this->authorizedOperations);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $errorCode = $reader->readInt16();
        $errorMessage = $reader->readCompactNullableString();
        $groupId = $reader->readCompactString();
        $groupState = $reader->readCompactString();
        $groupEpoch = $reader->readInt32();
        $assignmentEpoch = $reader->readInt32();

        if ($reader->readInt8() < 0) {
            $topology = null;
        } else {
            $topology = DescribedGroup\Topology::decode($reader, $version);
        }
        $membersCount = $reader->readCompactArrayLength();
        $members = [];

        for ($i = 0; $i < $membersCount; ++$i) {
            $item = DescribedGroup\Member::decode($reader, $version);
            $members[] = $item;
        }
        $authorizedOperations = $reader->readInt32();
        $unknownTags = $reader->readTaggedFields();

        return new self(
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            groupId: $groupId,
            groupState: $groupState,
            groupEpoch: $groupEpoch,
            assignmentEpoch: $assignmentEpoch,
            topology: $topology,
            members: $members,
            authorizedOperations: $authorizedOperations,
            unknownTags: $unknownTags,
        );
    }
}
