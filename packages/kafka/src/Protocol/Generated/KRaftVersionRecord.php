<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class KRaftVersionRecord implements Encodable, Decodable
{
    /**
     * @param int $version the version of the kraft version record
     * @param int $kRaftVersion the kraft protocol version
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $version,
        public int $kRaftVersion,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt16($this->version);
        $writer->writeInt16($this->kRaftVersion);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $versionField = $reader->readInt16();
        $kRaftVersion = $reader->readInt16();
        $unknownTags = $reader->readTaggedFields();

        return new self($versionField, $kRaftVersion, $unknownTags);
    }
}
