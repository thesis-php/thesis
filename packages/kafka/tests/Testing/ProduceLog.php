<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Psr\Log\LoggerInterface;

/**
 * Keeps the log of a run in memory. A test reads the produce attempts from
 * it. Give {@see logger()} to {@see Setup::logger()}.
 *
 * @internal
 */
final readonly class ProduceLog
{
    private MemoryLog $log;

    /**
     * @param \Closure(LogRecord): void ...$listeners see {@see MemoryLog::__construct()}
     */
    public function __construct(\Closure ...$listeners)
    {
        $this->log = new MemoryLog(...$listeners);
    }

    public function logger(): LoggerInterface
    {
        return $this->log;
    }

    /**
     * @return list<LogRecord>
     */
    public function records(string $message): array
    {
        return $this->log->records($message);
    }

    /**
     * @return list<mixed> the attempt of each produce request in the log
     */
    public function attempts(): array
    {
        return array_map(
            static fn(LogRecord $record) => $record->context['attempt'] ?? null,
            $this->records('producing batch'),
        );
    }

    /**
     * Waits until the log has at least $count produce requests.
     *
     * @param positive-int $count
     */
    public function waitForAttempts(Kafka $kafka, int $count): void
    {
        $kafka
            ->poll($this->attempts(...))
            ->expecting("{$count} produce attempts in the log")
            ->describedBy(static fn(array $attempts) => json_encode($attempts, JSON_THROW_ON_ERROR))
            ->until(static fn(array $attempts) => \count($attempts) >= $count)
        ;
    }
}
