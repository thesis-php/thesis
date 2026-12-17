<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;

/**
 * @api
 * @generated
 */
final readonly class ListTransactionsResponse implements Response
{
    /**
     * @param int $throttleTimeMs the duration in milliseconds for which the request was throttled due to a quota
     *     violation, or zero if the request did not violate any quota
     * @param int $errorCode the error code, or 0 if there was no error
     * @param list<string> $unknownStateFilters set of state filters provided in the request which were unknown to the
     *     transaction coordinator
     * @param list<ListTransactionsResponse\TransactionState> $transactionStates the current state of the transaction
     *     for the transactional id
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $throttleTimeMs,
        public int $errorCode,
        public array $unknownStateFilters,
        public array $transactionStates,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public static function decode(Reader $reader, int $version): static
    {
        $throttleTimeMs = $reader->readInt32();
        $errorCode = $reader->readInt16();
        $unknownStateFiltersCount = $reader->readCompactArrayLength();
        $unknownStateFilters = [];

        for ($i = 0; $i < $unknownStateFiltersCount; ++$i) {
            $item = $reader->readCompactString();
            $unknownStateFilters[] = $item;
        }
        $transactionStatesCount = $reader->readCompactArrayLength();
        $transactionStates = [];

        for ($i = 0; $i < $transactionStatesCount; ++$i) {
            $item = ListTransactionsResponse\TransactionState::decode($reader, $version);
            $transactionStates[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($throttleTimeMs, $errorCode, $unknownStateFilters, $transactionStates, $unknownTags);
    }
}
