<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ControllerRegistrationRequest;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class Listener implements Encodable, Decodable
{
    /**
     * @param string $name the name of the endpoint
     * @param string $host the hostname
     * @param int $port the port
     * @param int $securityProtocol the security protocol
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $name,
        public string $host,
        public int $port,
        public int $securityProtocol,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->name);
        $writer->writeCompactString($this->host);
        $writer->writeUint16($this->port);
        $writer->writeInt16($this->securityProtocol);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $name = $reader->readCompactString();
        $host = $reader->readCompactString();
        $port = $reader->readUint16();
        $securityProtocol = $reader->readInt16();
        $unknownTags = $reader->readTaggedFields();

        return new self($name, $host, $port, $securityProtocol, $unknownTags);
    }
}
