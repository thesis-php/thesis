<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class AddPartitionsToTxnResponse implements Response
{
    /**
     * @param int $throttleTimeMs duration in milliseconds for which the request was throttled due to a quota violation,
     *     or zero if the request did not violate any quota
     * @param int $errorCode the response top level error code
     * @param list<AddPartitionsToTxnResponse\AddPartitionsToTxnResult> $resultsByTransaction results categorized by
     *     transactional ID
     * @param list<AddPartitionsToTxnResponse\AddPartitionsToTxnTopicResult> $resultsByTopicV3AndBelow the results for
     *     each topic
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $throttleTimeMs,
        public int $errorCode,
        public array $resultsByTransaction,
        public array $resultsByTopicV3AndBelow,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 3;
        $throttleTimeMs = $reader->readInt32();
        $errorCode = 0;

        if ($version >= 4) {
            $errorCode = $reader->readInt16();
        }
        $resultsByTransaction = [];

        if ($version >= 4) {
            $resultsByTransactionCount = $reader->readCompactArrayLength();
            $resultsByTransaction = [];

            for ($i = 0; $i < $resultsByTransactionCount; ++$i) {
                $item = AddPartitionsToTxnResponse\AddPartitionsToTxnResult::decode($reader, $version);
                $resultsByTransaction[] = $item;
            }
        }
        $resultsByTopicV3AndBelow = [];

        if ($version <= 3) {
            if ($flexible) {
                $resultsByTopicV3AndBelowCount = $reader->readCompactArrayLength();
            } else {
                $resultsByTopicV3AndBelowCount = $reader->readArrayLength();
            }
            $resultsByTopicV3AndBelow = [];

            for ($i = 0; $i < $resultsByTopicV3AndBelowCount; ++$i) {
                $item = AddPartitionsToTxnResponse\AddPartitionsToTxnTopicResult::decode($reader, $version);
                $resultsByTopicV3AndBelow[] = $item;
            }
        }

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($throttleTimeMs, $errorCode, $resultsByTransaction, $resultsByTopicV3AndBelow, $unknownTags);
    }
}
