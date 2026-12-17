<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ShareGroupDescribeResponse\DescribedGroup;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Generated\ShareGroupDescribeResponse\Assignment;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class Member implements Encodable, Decodable
{
    /**
     * @param string $memberId the member ID
     * @param ?string $rackId the member rack ID
     * @param int $memberEpoch the current member epoch
     * @param string $clientId the client ID
     * @param string $clientHost the client host
     * @param list<string> $subscribedTopicNames the subscribed topic names
     * @param Assignment $assignment the current assignment
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $memberId,
        public ?string $rackId,
        public int $memberEpoch,
        public string $clientId,
        public string $clientHost,
        public array $subscribedTopicNames,
        public Assignment $assignment,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->memberId);
        $writer->writeCompactNullableString($this->rackId);
        $writer->writeInt32($this->memberEpoch);
        $writer->writeCompactString($this->clientId);
        $writer->writeCompactString($this->clientHost);
        $writer->writeCompactArrayLength(\count($this->subscribedTopicNames));

        foreach ($this->subscribedTopicNames as $item) {
            $writer->writeCompactString($item);
        }
        $this->assignment->encode($writer, $version);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $memberId = $reader->readCompactString();
        $rackId = $reader->readCompactNullableString();
        $memberEpoch = $reader->readInt32();
        $clientId = $reader->readCompactString();
        $clientHost = $reader->readCompactString();
        $subscribedTopicNamesCount = $reader->readCompactArrayLength();
        $subscribedTopicNames = [];

        for ($i = 0; $i < $subscribedTopicNamesCount; ++$i) {
            $item = $reader->readCompactString();
            $subscribedTopicNames[] = $item;
        }
        $assignment = Assignment::decode($reader, $version);
        $unknownTags = $reader->readTaggedFields();

        return new self(
            memberId: $memberId,
            rackId: $rackId,
            memberEpoch: $memberEpoch,
            clientId: $clientId,
            clientHost: $clientHost,
            subscribedTopicNames: $subscribedTopicNames,
            assignment: $assignment,
            unknownTags: $unknownTags,
        );
    }
}
