<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<UnregisterBrokerResponse>
 */
final readonly class UnregisterBrokerRequest implements Request
{
    public ApiKey $apiKey = ApiKey::UnregisterBroker;

    /**
     * @var class-string<UnregisterBrokerResponse>
     */
    public string $responseType = UnregisterBrokerResponse::class;

    /**
     * @param int $brokerId the broker ID to unregister
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $brokerId,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->brokerId);
        $writer->writeTaggedFields($this->unknownTags);
    }
}
