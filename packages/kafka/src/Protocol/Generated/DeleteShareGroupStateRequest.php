<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DeleteShareGroupStateResponse>
 */
final readonly class DeleteShareGroupStateRequest implements Request
{
    public ApiKey $apiKey = ApiKey::DeleteShareGroupState;

    /**
     * @var class-string<DeleteShareGroupStateResponse>
     */
    public string $responseType = DeleteShareGroupStateResponse::class;

    /**
     * @param string $groupId the group identifier
     * @param list<DeleteShareGroupStateRequest\DeleteStateData> $topics the data for the topics
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $groupId,
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->groupId);
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
