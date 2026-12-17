<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class JoinGroupResponse implements Response
{
    /**
     * @param int $throttleTimeMs the duration in milliseconds for which the request was throttled due to a quota
     *     violation, or zero if the request did not violate any quota
     * @param int $errorCode the error code, or 0 if there was no error
     * @param int $generationId the generation ID of the group
     * @param ?string $protocolType the group protocol name
     * @param ?string $protocolName the group protocol selected by the coordinator
     * @param string $leader the leader of the group
     * @param bool $skipAssignment true if the leader must skip running the assignment
     * @param string $memberId the member ID assigned by the group coordinator
     * @param list<JoinGroupResponse\JoinGroupResponseMember> $members the group members
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $throttleTimeMs,
        public int $errorCode,
        public int $generationId,
        public ?string $protocolType,
        public ?string $protocolName,
        public string $leader,
        public bool $skipAssignment,
        public string $memberId,
        public array $members,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 6;
        $throttleTimeMs = 0;

        if ($version >= 2) {
            $throttleTimeMs = $reader->readInt32();
        }
        $errorCode = $reader->readInt16();
        $generationId = $reader->readInt32();
        $protocolType = null;

        if ($version >= 7) {
            $protocolType = $reader->readCompactNullableString();
        }

        if ($version >= 7) {
            $protocolName = $reader->readCompactNullableString();
        } elseif ($flexible) {
            $protocolName = $reader->readCompactString();
        } else {
            $protocolName = $reader->readString();
        }

        if ($flexible) {
            $leader = $reader->readCompactString();
        } else {
            $leader = $reader->readString();
        }
        $skipAssignment = false;

        if ($version >= 9) {
            $skipAssignment = $reader->readBool();
        }

        if ($flexible) {
            $memberId = $reader->readCompactString();
        } else {
            $memberId = $reader->readString();
        }

        if ($flexible) {
            $membersCount = $reader->readCompactArrayLength();
        } else {
            $membersCount = $reader->readArrayLength();
        }
        $members = [];

        for ($i = 0; $i < $membersCount; ++$i) {
            $item = JoinGroupResponse\JoinGroupResponseMember::decode($reader, $version);
            $members[] = $item;
        }

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self(
            throttleTimeMs: $throttleTimeMs,
            errorCode: $errorCode,
            generationId: $generationId,
            protocolType: $protocolType,
            protocolName: $protocolName,
            leader: $leader,
            skipAssignment: $skipAssignment,
            memberId: $memberId,
            members: $members,
            unknownTags: $unknownTags,
        );
    }
}
