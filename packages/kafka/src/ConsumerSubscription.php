<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Thesis\Async\Awaitable;
use Thesis\Async\Cancelled;

/**
 * A handle to a consume loop that {@see Client::consume()} runs in a background task. The loop gives
 * the batches to the handler on its own. The handle stops it ({@see ConsumerContext::close()})
 * or waits for its end ({@see await()}).
 *
 * A subscription can be closed but not committed through: the handler commits through
 * the {@see ConsumerSession} that it gets.
 *
 * @api
 * @extends Awaitable<null>
 */
interface ConsumerSubscription extends ConsumerContext, Awaitable
{
    /**
     * Waits until the loop ends: it was closed, the client was stopped, or the handler or the consumer
     * threw. Use it to keep the caller alive for the lifetime of the subscription, or at shutdown to see
     * the failure of the loop.
     *
     * @throws Cancelled if the caller is cancelled outside a shield, even when the loop has ended
     * @throws \Throwable if the handler or consumer failed
     */
    public function await(): null;
}
