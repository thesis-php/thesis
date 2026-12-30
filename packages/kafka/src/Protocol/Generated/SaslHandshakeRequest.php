<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<SaslHandshakeResponse>
 */
final readonly class SaslHandshakeRequest implements Request
{
    public ApiKey $apiKey = ApiKey::SaslHandshake;

    /**
     * @var class-string<SaslHandshakeResponse>
     */
    public string $responseType = SaslHandshakeResponse::class;

    /**
     * @param string $mechanism the SASL mechanism chosen by the client
     */
    public function __construct(
        public string $mechanism,
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeString($this->mechanism);
    }
}
