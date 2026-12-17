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
final readonly class KeyValue implements Encodable, Decodable
{
    /**
     * @param string $key key of the config
     * @param string $value value of the config
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $key,
        public string $value,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->key);
        $writer->writeCompactString($this->value);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $key = $reader->readCompactString();
        $value = $reader->readCompactString();
        $unknownTags = $reader->readTaggedFields();

        return new self($key, $value, $unknownTags);
    }
}
