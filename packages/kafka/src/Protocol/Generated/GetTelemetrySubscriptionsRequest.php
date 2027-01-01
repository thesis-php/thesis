<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<GetTelemetrySubscriptionsResponse>
 */
final readonly class GetTelemetrySubscriptionsRequest implements Request
{
    public ApiKey $apiKey = ApiKey::GetTelemetrySubscriptions;

    /**
     * @var class-string<GetTelemetrySubscriptionsResponse>
     */
    public string $responseType = GetTelemetrySubscriptionsResponse::class;

    /**
     * @param UuidInterface $clientInstanceId unique id for this client instance, must be set to 0 on the first request
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public UuidInterface $clientInstanceId,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeUuid($this->clientInstanceId);
        $writer->writeTaggedFields($this->unknownTags);
    }
}
