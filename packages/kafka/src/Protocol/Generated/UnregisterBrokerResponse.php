<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class UnregisterBrokerResponse implements Response
{
    /**
     * @param int $throttleTimeMs duration in milliseconds for which the request was throttled due to a quota violation,
     *     or zero if the request did not violate any quota
     * @param int $errorCode the error code, or 0 if there was no error
     * @param ?string $errorMessage the top-level error message, or `null` if there was no top-level error
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $throttleTimeMs,
        public int $errorCode,
        public ?string $errorMessage,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $throttleTimeMs = $reader->readInt32();
        $errorCode = $reader->readInt16();
        $errorMessage = $reader->readCompactNullableString();
        $unknownTags = $reader->readTaggedFields();

        return new self($throttleTimeMs, $errorCode, $errorMessage, $unknownTags);
    }
}
