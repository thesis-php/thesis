<?php

declare(strict_types=1);

namespace Thesis\Async\Internal\Loop;

use Thesis\Async\Internal\Task;

/**
 * @internal
 */
final class WorkerPool
{
    private const int MAX_IDLE_FIBERS = 128;

    /**
     * @var list<\Fiber<Task|self, Task, void, mixed>>
     */
    private array $idleFibers = [];

    public function run(int|Task $task): void
    {
        $fiber = array_pop($this->idleFibers);

        if ($fiber !== null) {
            $fiber->resume($task);

            return;
        }

        new \Fiber(static function (int|Task $task, self $pool) {
            while (true) {
                if (\is_int($task)) {
                    Task::dispatch(-$task);
                } else {
                    $task->run();
                }
                unset($task);

                if (\count($pool->idleFibers) >= self::MAX_IDLE_FIBERS) {
                    return;
                }

                /** @var \Fiber<Task|self, Task, void, mixed> */
                $fiber = \Fiber::getCurrent();
                $pool->idleFibers[] = $fiber;
                unset($fiber);

                /** @var Task */
                $task = \Fiber::suspend();
            }
        })->start($task, $this);
    }
}
