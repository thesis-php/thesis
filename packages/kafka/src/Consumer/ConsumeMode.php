<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer;

use Thesis\Kafka\Consumer;

/**
 * How {@see Consumer::consume()} yields record batches.
 *
 * @api
 */
enum ConsumeMode
{
    /**
     * A bounded read.
     *
     * Waits for the first batch for at most {@see Config::$pollTimeout}, then also yields the batches
     * that are in the buffer of the consumer at this moment, without a wait, and ends. When the time
     * ends before the first batch, the iterable is empty.
     *
     * Suits a loop that handles a chunk of work at a time and decides when to ask for more:
     * read a chunk, process it, commit, repeat.
     */
    case Poll;

    /**
     * A continuous stream.
     *
     * Yields batches as they arrive and waits while the buffer is empty. Ends only when the consumer
     * is closed. To bound it, run the iteration in `timeout()` or `timeoutOr()` of thesis/async.
     *
     * Suits a long-running consumer that handles records as a flow, such as a daemon that handles
     * each record and never returns to a higher-level loop.
     */
    case Stream;
}
