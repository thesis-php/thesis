<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Psr\Log\LogLevel;
use Time\Duration;

/**
 * A record of {@see MemoryLog}.
 *
 * @internal
 */
final readonly class LogRecord
{
    /**
     * @param string $level a level of {@see LogLevel}
     * @param array<array-key, mixed> $context
     * @param Duration $time the time of the event loop when the record was logged
     */
    public function __construct(
        public string $level,
        public string $message,
        public array $context,
        public Duration $time,
    ) {}
}
