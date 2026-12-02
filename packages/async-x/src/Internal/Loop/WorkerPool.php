<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Task;

/**
 * @internal
 */
final class WorkerPool
{
    private const int MAX_IDLE_FIBERS = 128;

    /**
     * @var array<int, \Fiber<Task|self, Task, void, mixed>>
     */
    private array $idleFibers = [];

    private bool $isClosed = false;

    public function run(Task $task): void
    {
        $fiber = array_pop($this->idleFibers);

        if ($fiber !== null) {
            $fiber->resume($task);

            return;
        }

        new \Fiber(static function (Task $task, self $pool) {
            $id = spl_object_id(\Fiber::getCurrent() ?? throw new \LogicException());

            while (true) {
                $task->run();
                unset($task);

                if ($pool->isClosed || \count($pool->idleFibers) >= self::MAX_IDLE_FIBERS) {
                    return;
                }

                /** @var \Fiber<Task|self, Task, void, mixed> */
                $fiber = \Fiber::getCurrent();
                $pool->idleFibers[$id] = $fiber;
                unset($fiber);

                try {
                    do {
                        unset($task);
                        /** @var Task $task */
                        $task = \Fiber::suspend();
                        // @phpstan-ignore isset.offset (The pool checks out the worker before resuming it.)
                    } while (isset($pool->idleFibers[$id]));

                    // @phpstan-ignore if.alwaysFalse (A virtual run can close the pool while the worker is idle.)
                    if ($pool->isClosed) {
                        return;
                    }
                } catch (\Throwable $error) {
                    unset($pool->idleFibers[$id]);

                    throw $error;
                }
            }
        })->start($task, $this);
    }

    public function close(): void
    {
        $this->isClosed = true;
        $this->idleFibers = [];
    }
}
