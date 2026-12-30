<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<AddRaftVoterResponse>
 */
final readonly class AddRaftVoterRequest implements Request
{
    /**
     * @param ?string $clusterId the cluster id
     * @param int $timeoutMs the maximum time to wait for the request to complete before returning
     * @param int $voterId the replica id of the voter getting added to the topic partition
     * @param UuidInterface $voterDirectoryId the directory id of the voter getting added to the topic partition
     * @param list<AddRaftVoterRequest\Listener> $listeners the endpoints that can be used to communicate with the voter
     * @param bool $ackWhenCommitted When true, return a response after the new voter set is committed. Otherwise,
     *     return after the leader writes the changes locally.
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public ?string $clusterId,
        public int $timeoutMs,
        public int $voterId,
        public UuidInterface $voterDirectoryId,
        public array $listeners,
        public bool $ackWhenCommitted,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::AddRaftVoter;
    }

    public function responseType(): string
    {
        return AddRaftVoterResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactNullableString($this->clusterId);
        $writer->writeInt32($this->timeoutMs);
        $writer->writeInt32($this->voterId);
        $writer->writeUuid($this->voterDirectoryId);
        $writer->writeCompactArrayLength(\count($this->listeners));

        foreach ($this->listeners as $item) {
            $item->encode($writer, $version);
        }

        if ($version >= 1) {
            $writer->writeBool($this->ackWhenCommitted);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
