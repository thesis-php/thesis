<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\DescribeTransactionsResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class TransactionState implements Encodable, Decodable
{
    /**
     * @param int $errorCode the error code
     * @param string $transactionalId the transactional id
     * @param string $transactionState the current transaction state of the producer
     * @param int $transactionTimeoutMs the timeout in milliseconds for the transaction
     * @param int $transactionStartTimeMs the start time of the transaction in milliseconds
     * @param int $producerId the current producer id associated with the transaction
     * @param int $producerEpoch the current epoch associated with the producer id
     * @param list<TransactionState\TopicData> $topics The set of partitions included in the current transaction (if
     *     active). When a transaction is preparing to commit or abort, this will include only partitions which do not
     *     have markers.
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $errorCode,
        public string $transactionalId,
        public string $transactionState,
        public int $transactionTimeoutMs,
        public int $transactionStartTimeMs,
        public int $producerId,
        public int $producerEpoch,
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt16($this->errorCode);
        $writer->writeCompactString($this->transactionalId);
        $writer->writeCompactString($this->transactionState);
        $writer->writeInt32($this->transactionTimeoutMs);
        $writer->writeInt64($this->transactionStartTimeMs);
        $writer->writeInt64($this->producerId);
        $writer->writeInt16($this->producerEpoch);
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $errorCode = $reader->readInt16();
        $transactionalId = $reader->readCompactString();
        $transactionState = $reader->readCompactString();
        $transactionTimeoutMs = $reader->readInt32();
        $transactionStartTimeMs = $reader->readInt64();
        $producerId = $reader->readInt64();
        $producerEpoch = $reader->readInt16();
        $topicsCount = $reader->readCompactArrayLength();
        $topics = [];

        for ($i = 0; $i < $topicsCount; ++$i) {
            $item = TransactionState\TopicData::decode($reader, $version);
            $topics[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self(
            errorCode: $errorCode,
            transactionalId: $transactionalId,
            transactionState: $transactionState,
            transactionTimeoutMs: $transactionTimeoutMs,
            transactionStartTimeMs: $transactionStartTimeMs,
            producerId: $producerId,
            producerEpoch: $producerEpoch,
            topics: $topics,
            unknownTags: $unknownTags,
        );
    }
}
