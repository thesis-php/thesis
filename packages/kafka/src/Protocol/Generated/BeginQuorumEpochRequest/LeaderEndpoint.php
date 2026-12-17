<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\BeginQuorumEpochRequest;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class LeaderEndpoint implements Encodable, Decodable
{
    /**
     * @param string $name the name of the endpoint
     * @param string $host the node's hostname
     * @param int $port the node's port
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $name,
        public string $host,
        public int $port,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 1;
        $writer->writeCompactString($this->name);
        $writer->writeCompactString($this->host);
        $writer->writeUint16($this->port);

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 1;
        $name = $reader->readCompactString();
        $host = $reader->readCompactString();
        $port = $reader->readUint16();

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($name, $host, $port, $unknownTags);
    }
}
