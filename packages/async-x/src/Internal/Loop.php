<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Thesis\AsyncX\Internal\Loop\Clock;
use Time\Duration;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class Loop
{
    private const int MAX_IDLE_FIBERS = 128;

    public static function get(): self
    {
        /** @var self */
        static $loop = new self();

        return $loop;
    }

    /**
     * @var \SplQueue<Task|Suspension|(\Closure(): void)>
     */
    private readonly \SplQueue $queue;

    private readonly Context $poll;

    private readonly Clock $clock;

    /**
     * @var list<\Fiber<Task|self, Task, void, mixed>>
     */
    private array $idleFibers = [];

    private int $streamCount = 0;

    private function __construct()
    {
        $this->queue = new \SplQueue();
        $this->poll = new Context();
        $this->clock = new Clock();
    }

    /**
     * @param Task|Suspension|(\Closure(): void) $work
     */
    public function queue(Task|Suspension|\Closure $work): void
    {
        $this->queue->enqueue($work);
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return \Closure(): void disarms the timer
     */
    public function watchTimer(Duration $duration, \Closure|Suspension $onExpiry): \Closure
    {
        return $this->clock->arm($duration, $onExpiry);
    }

    /**
     * @param resource $stream
     * @param non-empty-list<Event> $events
     * @param \Closure(): void $callback
     * @return \Closure(): void stops watching the stream
     */
    public function watchStream(mixed $stream, array $events, \Closure $callback): \Closure
    {
        $watcher = $this->poll->add(
            handle: new \StreamPollHandle($stream),
            events: $events,
            data: $callback,
        );
        ++$this->streamCount;

        $streamCount = & $this->streamCount;

        return static function () use (&$watcher, &$streamCount) {
            if ($watcher !== null) {
                $watcher->remove();
                --$streamCount;
                $watcher = null;
            }
        };
    }

    public function tick(): void
    {
        $this->runReady();
        $this->poll(ZERO);
    }

    /**
     * @param \Closure(): bool $isFinished
     */
    public function runUntil(\Closure $isFinished): void
    {
        do {
            $this->runReady();
            $timeout = !$isFinished() && $this->queue->isEmpty() ? $this->clock->tillNext() : ZERO;

            if ($timeout === null && $this->streamCount === 0) {
                throw new \LogicException('The loop has no work that can complete the wait.');
            }

            $this->poll($timeout);
        } while (!$isFinished());
    }

    private function runReady(): void
    {
        $ready = $this->queue->count();

        if ($ready === 0) {
            return;
        }

        do {
            $work = $this->queue->dequeue();

            if ($work instanceof Task) {
                $this->runTask($work);
            } elseif ($work instanceof Suspension) {
                $work->resumeFiber();
            } else {
                $work();
            }

            unset($work);
        } while (--$ready > 0 && !$this->queue->isEmpty());
    }

    private function runTask(Task $task): void
    {
        $fiber = array_pop($this->idleFibers);

        if ($fiber !== null) {
            $fiber->resume($task);

            return;
        }

        new \Fiber(static function (Task $task, self $loop) {
            while (true) {
                $task->run();
                unset($task);

                if (\count($loop->idleFibers) >= self::MAX_IDLE_FIBERS) {
                    return;
                }

                /** @var \Fiber<Task|self, Task, void, mixed> */
                $fiber = \Fiber::getCurrent();
                $loop->idleFibers[] = $fiber;
                unset($fiber);

                /** @var Task $task */
                $task = \Fiber::suspend();
            }
        })->start($task, $this);
    }

    private function poll(?Duration $timeout): void
    {
        if ($this->streamCount > 0 || $timeout === null || $timeout > ZERO) {
            foreach ($this->poll->wait($timeout) as $watcher) {
                if ($watcher->isActive()) {
                    /** @phpstan-ignore callable.nonCallable */
                    $watcher->getData()();
                }
            }
        }

        $this->clock->fireExpired(Clock::now());
    }
}
