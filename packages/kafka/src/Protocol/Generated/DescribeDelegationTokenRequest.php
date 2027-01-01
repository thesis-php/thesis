<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeDelegationTokenResponse>
 */
final readonly class DescribeDelegationTokenRequest implements Request
{
    public ApiKey $apiKey = ApiKey::DescribeDelegationToken;

    /**
     * @var class-string<DescribeDelegationTokenResponse>
     */
    public string $responseType = DescribeDelegationTokenResponse::class;

    /**
     * @param ?list<DescribeDelegationTokenRequest\DescribeDelegationTokenOwner> $owners each owner that we want to
     *     describe delegation tokens for, or null to describe all tokens
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public ?array $owners,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 2;

        if ($this->owners === null) {
            if ($flexible) {
                $writer->writeCompactNullableArrayLength(null);
            } else {
                $writer->writeNullableArrayLength(null);
            }
        } else {
            if ($flexible) {
                $writer->writeCompactNullableArrayLength(\count($this->owners));
            } else {
                $writer->writeNullableArrayLength(\count($this->owners));
            }

            foreach ($this->owners as $item) {
                $item->encode($writer, $version);
            }
        }

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }
}
