<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class InitializeShareGroupStateResponse implements Response
{
    /**
     * @param list<InitializeShareGroupStateResponse\InitializeStateResult> $results the initialization results
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $results,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $resultsCount = $reader->readCompactArrayLength();
        $results = [];

        for ($i = 0; $i < $resultsCount; ++$i) {
            $item = InitializeShareGroupStateResponse\InitializeStateResult::decode($reader, $version);
            $results[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($results, $unknownTags);
    }
}
