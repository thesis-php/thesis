<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<ApiVersionsResponse>
 */
final readonly class ApiVersionsRequest implements Request
{
    /**
     * @param string $clientSoftwareName the name of the client
     * @param string $clientSoftwareVersion the version of the client
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $clientSoftwareName,
        public string $clientSoftwareVersion,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::ApiVersions;
    }

    public function responseType(): string
    {
        return ApiVersionsResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 3;

        if ($version >= 3) {
            $writer->writeCompactString($this->clientSoftwareName);
        }

        if ($version >= 3) {
            $writer->writeCompactString($this->clientSoftwareVersion);
        }

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }
}
