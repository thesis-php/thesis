<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use function Thesis\Async\now;

/**
 * A PSR-3 logger that keeps its records in memory, so a test can check the log or react to a record.
 * Give it to {@see Setup::logger()}.
 *
 * @internal
 */
final class MemoryLog extends AbstractLogger
{
    /**
     * @var list<LogRecord>
     */
    private array $records = [];

    /**
     * @var list<\Closure(LogRecord): void>
     */
    private readonly array $listeners;

    /**
     * @param \Closure(LogRecord): void ...$listeners called with every record when it is logged:
     *     they must not suspend, the record may come from the reader of a connection
     */
    public function __construct(\Closure ...$listeners)
    {
        $this->listeners = array_values($listeners);
    }

    /**
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        \assert(\is_string($level));

        $record = new LogRecord($level, (string) $message, $context, now());
        $this->records[] = $record;

        foreach ($this->listeners as $listener) {
            $listener($record);
        }
    }

    /**
     * Returns the records with this message and level, or all records when both are null.
     *
     * @param ?string $level a level of {@see LogLevel}
     * @return list<LogRecord>
     */
    public function records(?string $message = null, ?string $level = null): array
    {
        return array_values(array_filter(
            $this->records,
            static fn(LogRecord $record) => ($message === null || $record->message === $message)
                && ($level === null || $record->level === $level),
        ));
    }
}
