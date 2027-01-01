<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Kafka\Producer;
use Time\Duration;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\sec;

/**
 * A call of {@see Producer::produce()} in a task of its own, for a call that may wait before its records
 * are in batches: for a slow partition or for the metadata of a topic. The scenario goes on while the call waits
 * and sees whether the call has handed its records over in time.
 *
 * @internal
 * @template T
 */
final readonly class ProduceCall
{
    private const int DEFAULT_WAIT_SECONDS = 10;

    /**
     * Starts the call in a task of $tasks and waits until the call has ended: produce() returns once
     * the records are in batches.
     *
     * The task fails when the call fails, and a failed task that nobody awaits at that moment fails $tasks.
     * So a call that may fail catches its exception, for example with {@see \Thesis\Kafka\thrown()}.
     *
     * @template TResult
     * @param \Closure(): TResult $call one call of produce()
     * @param ?Duration $within how long to wait for the hand-over, 10 s if null
     * @return self<TResult>
     */
    public static function start(Group $tasks, \Closure $call, ?Duration $within = null): self
    {
        $task = $tasks->task($call);

        $isHandedOver = timeoutOr(
            limit: $within ?? sec(self::DEFAULT_WAIT_SECONDS),
            body: static function () use ($task) {
                $task->await();

                return true;
            },
            default: false,
        );

        return new self($task, $isHandedOver);
    }

    /**
     * @param Task<T> $task the task of the call
     * @param bool $isHandedOver the call has ended within the time of {@see start()}
     */
    private function __construct(
        public Task $task,
        public bool $isHandedOver,
    ) {}
}
