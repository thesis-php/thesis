<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeUserScramCredentialsResponse>
 */
final readonly class DescribeUserScramCredentialsRequest implements Request
{
    public ApiKey $apiKey = ApiKey::DescribeUserScramCredentials;

    /**
     * @var class-string<DescribeUserScramCredentialsResponse>
     */
    public string $responseType = DescribeUserScramCredentialsResponse::class;

    /**
     * @param ?list<DescribeUserScramCredentialsRequest\UserName> $users the users to describe, or null/empty to
     *     describe all users
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public ?array $users,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        if ($this->users === null) {
            $writer->writeCompactNullableArrayLength(null);
        } else {
            $writer->writeCompactNullableArrayLength(\count($this->users));

            foreach ($this->users as $item) {
                $item->encode($writer, $version);
            }
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
