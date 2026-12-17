<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<RemoveRaftVoterResponse>
 */
final readonly class RemoveRaftVoterRequest implements Request
{
    /**
     * @param ?string $clusterId the cluster id of the request
     * @param int $voterId the replica id of the voter getting removed from the topic partition
     * @param UuidInterface $voterDirectoryId the directory id of the voter getting removed from the topic partition
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public ?string $clusterId,
        public int $voterId,
        public UuidInterface $voterDirectoryId,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::RemoveRaftVoter;
    }

    public function responseType(): string
    {
        return RemoveRaftVoterResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactNullableString($this->clusterId);
        $writer->writeInt32($this->voterId);
        $writer->writeUuid($this->voterDirectoryId);
        $writer->writeTaggedFields($this->unknownTags);
    }
}
