<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer;

/**
 * Identifies who set {@see Record::$timestamp}.
 *
 * @api
 */
enum TimestampType: int
{
    case CreateTime = 0;
    case LogAppendTime = 1;
}
