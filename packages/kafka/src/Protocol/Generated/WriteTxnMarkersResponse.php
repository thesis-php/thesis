<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class WriteTxnMarkersResponse implements Response
{
    /**
     * @param list<WriteTxnMarkersResponse\WritableTxnMarkerResult> $markers the results for writing makers
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $markers,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 1;

        if ($flexible) {
            $markersCount = $reader->readCompactArrayLength();
        } else {
            $markersCount = $reader->readArrayLength();
        }
        $markers = [];

        for ($i = 0; $i < $markersCount; ++$i) {
            $item = WriteTxnMarkersResponse\WritableTxnMarkerResult::decode($reader, $version);
            $markers[] = $item;
        }

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($markers, $unknownTags);
    }
}
