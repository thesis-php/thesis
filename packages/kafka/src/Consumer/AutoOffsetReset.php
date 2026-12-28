<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer;

use Thesis\Kafka\Client;
use Thesis\Kafka\Exception\InvalidConfiguration;
use Thesis\Kafka\Exception\NoOffsetForPartitions;
use Thesis\Kafka\Exception\OffsetOutOfRange;

/**
 * Where a consumer starts when it has no committed offset, and where it goes
 * on when its position is out of the range of the log.
 *
 * @api
 */
enum AutoOffsetReset: int
{
    /**
     * Do not choose a position. A group consumer without a committed offset
     * throws {@see NoOffsetForPartitions}. A position
     * out of range throws {@see OffsetOutOfRange}.
     * Without a group, {@see Client::createPartitionConsumer()} requires an offset for each partition.
     * {@see Client::createConsumer()} throws {@see InvalidConfiguration}.
     */
    case None = 0;

    /**
     * Start from the earliest available offset in the log.
     */
    case Earliest = -2;

    /**
     * Start from the next offset to be produced (only new records).
     */
    case Latest = -1;
}
