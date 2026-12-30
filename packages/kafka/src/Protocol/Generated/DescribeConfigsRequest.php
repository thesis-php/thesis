<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeConfigsResponse>
 */
final readonly class DescribeConfigsRequest implements Request
{
    public ApiKey $apiKey = ApiKey::DescribeConfigs;

    /**
     * @var class-string<DescribeConfigsResponse>
     */
    public string $responseType = DescribeConfigsResponse::class;

    /**
     * @param list<DescribeConfigsRequest\DescribeConfigsResource> $resources the resources whose configurations we want
     *     to describe
     * @param bool $includeSynonyms true if we should include all synonyms
     * @param bool $includeDocumentation true if we should include configuration documentation
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $resources,
        public bool $includeSynonyms,
        public bool $includeDocumentation,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 4;

        if ($flexible) {
            $writer->writeCompactArrayLength(\count($this->resources));
        } else {
            $writer->writeArrayLength(\count($this->resources));
        }

        foreach ($this->resources as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeBool($this->includeSynonyms);

        if ($version >= 3) {
            $writer->writeBool($this->includeDocumentation);
        }

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }
}
