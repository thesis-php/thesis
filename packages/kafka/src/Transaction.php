<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Thesis\Async\Awaitable;

/**
 * One transaction. Acknowledgements report delivery, only commit makes records visible to committed readers.
 *
 * @api
 */
interface Transaction
{
    /**
     * @param non-empty-list<Producer\Record>|Producer\Record $records
     * @return ($records is non-empty-list<Producer\Record> ? non-empty-list<Awaitable<Producer\Produced>> : Awaitable<Producer\Produced>)
     * @throws Exception
     */
    public function produce(array|Producer\Record $records): array|Awaitable;

    /**
     * @param non-empty-list<Producer\Record>|Producer\Record $records
     * @return ($records is non-empty-list<Producer\Record> ? non-empty-list<Producer\Produced> : Producer\Produced)
     * @throws Exception
     */
    public function produceSync(array|Producer\Record $records): array|Producer\Produced;

    /**
     * @throws Exception
     */
    public function flush(): void;

    /**
     * Includes the next offset after the highest record of each partition.
     *
     * @param non-empty-list<Consumer\Record>|Consumer\Record $records
     * @throws Exception
     */
    public function sendOffsets(Consumer $consumer, array|Consumer\Record $records): void;

    /**
     * @throws Exception
     */
    public function commit(): void;

    /**
     * @throws Exception
     */
    public function abort(): void;
}
