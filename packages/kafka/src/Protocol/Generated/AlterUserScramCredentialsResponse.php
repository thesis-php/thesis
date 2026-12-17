<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class AlterUserScramCredentialsResponse implements Response
{
    /**
     * @param int $throttleTimeMs the duration in milliseconds for which the request was throttled due to a quota
     *     violation, or zero if the request did not violate any quota
     * @param list<AlterUserScramCredentialsResponse\AlterUserScramCredentialsResult> $results the results for deletions
     *     and alterations, one per affected user
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $throttleTimeMs,
        public array $results,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $throttleTimeMs = $reader->readInt32();
        $resultsCount = $reader->readCompactArrayLength();
        $results = [];

        for ($i = 0; $i < $resultsCount; ++$i) {
            $item = AlterUserScramCredentialsResponse\AlterUserScramCredentialsResult::decode($reader, $version);
            $results[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($throttleTimeMs, $results, $unknownTags);
    }
}
