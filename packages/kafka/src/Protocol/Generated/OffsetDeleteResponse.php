<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;

/**
 * @api
 * @generated
 */
final readonly class OffsetDeleteResponse implements Response
{
    /**
     * @param int $errorCode the top-level error code, or 0 if there was no error
     * @param int $throttleTimeMs the duration in milliseconds for which the request was throttled due to a quota
     *     violation, or zero if the request did not violate any quota
     * @param list<OffsetDeleteResponse\OffsetDeleteResponseTopic> $topics the responses for each topic
     */
    public function __construct(
        public int $errorCode,
        public int $throttleTimeMs,
        public array $topics,
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $errorCode = $reader->readInt16();
        $throttleTimeMs = $reader->readInt32();
        $topicsCount = $reader->readArrayLength();
        $topics = [];

        for ($i = 0; $i < $topicsCount; ++$i) {
            $item = OffsetDeleteResponse\OffsetDeleteResponseTopic::decode($reader, $version);
            $topics[] = $item;
        }

        return new self($errorCode, $throttleTimeMs, $topics);
    }
}
