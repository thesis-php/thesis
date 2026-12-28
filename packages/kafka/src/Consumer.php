<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Thesis\Async\Cancelled;

/**
 * Consumes records from the topics it was created for. The topics are fixed at creation:
 * to read other topics, create another consumer.
 *
 * Pull-based: {@see consume()} returns what has been fetched, grouped into batches of one partition.
 * A commit is offset-based and only for a member of a group.
 *
 * @api
 */
interface Consumer extends ConsumerSession
{
    /**
     * Yields record batches from the buffer of the consumer. Each batch is a non-empty list of records
     * of one partition, in offset order. $mode says when the iterable ends, see {@see Consumer\ConsumeMode}.
     *
     * {@see Consumer\ConsumeMode::Poll} is bounded by the pollTimeout of the config.
     * {@see Consumer\ConsumeMode::Stream} runs until {@see close()}. To bound the wait, run the iteration
     * in `timeout()` or `timeoutOr()`: when the task that iterates is cancelled, the cancellation leaves
     * the iteration, the consumer stays open, and the batches in the buffer stay for the next consume().
     *
     * Only one consume() reads at a time: the consumer drives a single cursor over its buffer, so
     * a second reader would split the batches with the first. A call while another iterable holds
     * the consumer throws {@see Exception\ConsumerBusy}. An iterable holds the consumer from the call
     * until its iteration ends or the iterable is destroyed. A call on a closed consumer throws
     * {@see Exception\ConsumerClosed}.
     *
     * After {@see close()} the iterable gives no other batch and ends without an exception.
     *
     * {@see Exception\DecompressedSizeExceeded} ends this iteration and pauses only the affected partition.
     * Call {@see seek()} to resume it and iterate consume() again.
     * A fatal error stops the fetch and closes the consumer and its connections.
     * A dynamic member leaves the group. The waiting iteration throws the error, or the next one when none is waiting.
     * Later calls throw {@see Exception\ConsumerClosed}.
     *
     * @return iterable<non-empty-list<Consumer\Record>>
     * @throws Exception\ConsumerClosed if the consumer is closed
     * @throws Exception\ConsumerBusy if another consume() holds the consumer
     * @throws Exception\RequestTimedOut if a group request or a request to start a direct consumer timed out
     * @throws Cancelled if the caller was cancelled while waiting for setup
     * @throws Exception
     */
    public function consume(Consumer\ConsumeMode $mode = Consumer\ConsumeMode::Stream): iterable;
}
