<?php

declare(strict_types=1);

namespace Thesis\Kafka;

/**
 * @api
 */
interface TransactSession
{
    /**
     * Process batches until close(), committing each batch's offsets and output in its own transaction.
     * After a rebalance, retry with the next batch from the current assignment.
     * The handler may see the same records again. Its exceptions propagate to the caller.
     *
     * @param callable(non-empty-list<Consumer\Record>, Transaction): void $handler
     * @throws \Throwable
     */
    public function process(callable $handler): void;

    /**
     * Stop waiting for input. During a batch, request shutdown after its transaction ends.
     *
     * @throws Exception
     */
    public function close(): void;
}
