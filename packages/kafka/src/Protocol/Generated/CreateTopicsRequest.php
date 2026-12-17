<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<CreateTopicsResponse>
 */
final readonly class CreateTopicsRequest implements Request
{
    /**
     * @param list<CreateTopicsRequest\CreatableTopic> $topics the topics to create
     * @param int $timeoutMs how long to wait in milliseconds before timing out the request
     * @param bool $validateOnly if true, check that the topics can be created as specified, but don't create anything
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $topics,
        public int $timeoutMs,
        public bool $validateOnly,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::CreateTopics;
    }

    public function responseType(): string
    {
        return CreateTopicsResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 5;

        if ($flexible) {
            $writer->writeCompactArrayLength(\count($this->topics));
        } else {
            $writer->writeArrayLength(\count($this->topics));
        }

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeInt32($this->timeoutMs);
        $writer->writeBool($this->validateOnly);

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }
}
