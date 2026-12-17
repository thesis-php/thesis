<?php

declare(strict_types=1);

namespace Thesis\Kafka;

/**
 * The smallest control over a running consumer: stop it. For a caller that may stop a subscription
 * but neither reads nor commits.
 *
 * @api
 */
interface ConsumerContext
{
    /**
     * Stops the fetch and closes the connections. A dynamic member leaves the group.
     * A static member keeps its slot until its session expires. Idempotent.
     *
     * The graceful steps (the last commit of autocommit, the leave) have time limits of their own
     * and run to the end also when the caller is cancelled, so the consumer is closed when the call returns.
     *
     * @throws Exception
     */
    public function close(): void;
}
