<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Crc32;
use Thesis\Kafka\Exception\InvalidConfiguration;
use Thesis\Kafka\Exception\ProduceTimedOut;
use Thesis\Kafka\Producer;
use Time\Duration;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

/**
 * @api
 */
final readonly class Config
{
    public const int DEFAULT_LINGER_MS = 5;
    public const int DEFAULT_BATCH_SIZE = 16384; // 16Kb
    public const int DEFAULT_PRODUCE_TIMEOUT_SECS = 30;
    public const int DEFAULT_PRODUCE_ATTEMPTS = 10;
    public const int DEFAULT_MAX_INFLIGHT_PRODUCE_REQUESTS = 1;

    /**
     * How long an open batch waits for more records before it is sent. A zero duration sends a batch
     * only when it is full or on {@see Producer::flush()}.
     */
    public Duration $linger;

    /**
     * The time that the broker can wait for the replicas. It is sent in each
     * Produce request. One attempt waits for an answer at most this time plus
     * {@see \Thesis\Kafka\Config::$requestTimeout}. An attempt without an
     * answer in this time is retried like a lost connection.
     */
    public Duration $produceTimeout;

    /**
     * @param ?non-empty-string $defaultTopic
     * @param ?Duration $linger see {@see self::$linger}, 5 ms if null
     * @param ?Duration $produceTimeout see {@see self::$produceTimeout}, 30 s if null
     * @param positive-int $produceAttempts The number of attempts to send a batch, also after a timeout.
     *                                      When the last attempt gets no answer, the records fail with
     *                                      {@see ProduceTimedOut}. Without
     *                                      $enableIdempotence, a retry can write the batch twice.
     * @param positive-int $batchSize
     * @param positive-int $maxInflightProduceRequest Maximum number of in-flight produce batches per partition. Higher
     *                                          values pipeline responses for throughput, but only the idempotent
     *                                          producer can keep ordering across them.
     * @param bool $enableIdempotence requires acks=All — the broker can only guarantee
     *                         de-duplication for durably-replicated writes
     * @throws InvalidConfiguration
     */
    public function __construct(
        public ?string $defaultTopic = null,
        ?Duration $linger = null,
        ?Duration $produceTimeout = null,
        public int $produceAttempts = self::DEFAULT_PRODUCE_ATTEMPTS,
        public int $batchSize = self::DEFAULT_BATCH_SIZE,
        public Acks $acks = Acks::All,
        public Compressor $compressor = Compressor\None::Compressor,
        public Crc32 $crc32 = new Crc32\Native(),
        public Partitioner $partitioner = new Partitioner\Hash(),
        public bool $flushManually = false,
        public int $maxInflightProduceRequest = self::DEFAULT_MAX_INFLIGHT_PRODUCE_REQUESTS,
        public bool $enableIdempotence = false,
    ) {
        if ($enableIdempotence && $acks !== Acks::All) {
            throw new InvalidConfiguration('Idempotent producer requires Acks::All');
        }

        if ($enableIdempotence && $maxInflightProduceRequest !== 1) {
            throw new InvalidConfiguration(
                'Idempotent producer requires $maxInflightProduceRequest=1',
            );
        }

        $this->linger = $linger ?? ms(self::DEFAULT_LINGER_MS);
        $this->produceTimeout = $produceTimeout ?? sec(self::DEFAULT_PRODUCE_TIMEOUT_SECS);
    }
}
