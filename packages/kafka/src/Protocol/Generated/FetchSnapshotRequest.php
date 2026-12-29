<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<FetchSnapshotResponse>
 */
final readonly class FetchSnapshotRequest implements Request
{
    /**
     * @param ?string $clusterId the clusterId if known, this is used to validate metadata fetches prior to broker
     *     registration
     * @param int $replicaId the broker ID of the follower
     * @param int $maxBytes the maximum bytes to fetch from all of the snapshots
     * @param list<FetchSnapshotRequest\TopicSnapshot> $topics the topics to fetch
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public ?string $clusterId,
        public int $replicaId,
        public int $maxBytes,
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::FetchSnapshot;
    }

    public function responseType(): string
    {
        return FetchSnapshotResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->replicaId);
        $writer->writeInt32($this->maxBytes);
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $taggedFields = new UnknownTags(iterator_to_array($this->unknownTags));

        if (isset($taggedFields[0])) {
            throw new \UnexpectedValueException('Unknown tag 0 collides with known field ClusterId.');
        }

        if ($this->clusterId !== null) {
            $tagWriter = new Writer();
            $tagWriter->writeCompactNullableString($this->clusterId);
            $taggedFields[0] = (string) $tagWriter;
        }
        $writer->writeTaggedFields($taggedFields);
    }
}
