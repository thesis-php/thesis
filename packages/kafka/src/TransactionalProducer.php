<?php

declare(strict_types=1);

namespace Thesis\Kafka;

/**
 * @api
 */
interface TransactionalProducer
{
    /**
     * @throws Exception
     */
    public function beginTransaction(): Transaction;

    /**
     * Commits on return and aborts on failure. Only the producer can end this transaction.
     *
     * @template T
     * @param callable(Transaction): T $fn
     * @return T
     * @throws \Throwable
     */
    public function transactional(callable $fn): mixed;

    /**
     * Aborts an open transaction before closing.
     *
     * @throws Exception
     */
    public function close(): void;
}
