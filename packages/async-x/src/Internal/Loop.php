<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Thesis\AsyncX\Internal\Loop\Clock;
use Time\Duration;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class Loop
{
    private const int MAX_IDLE_FIBERS = 128;

    private static ?self $active = null;

    public static function get(): self
    {
        return self::$active ??= new self(Clock::real());
    }

    /**
     * @template T
     * @param \Closure(): T $body
     * @return T
     */
    public static function virtualTime(\Closure $body, ?int $seed): mixed
    {
        $previous = self::$active;
        $loop = new self(
            clock: Clock::virtual(),
            randomizer: $seed === null ? null : new Randomizer(new Xoshiro256StarStar($seed)),
        );
        self::$active = $loop;

        try {
            $fiber = new \Fiber($body);
            $fiber->start();
            if (!$fiber->isTerminated()) {
                $loop->runUntil($fiber->isTerminated(...));
            }

            return $fiber->getReturn();
        } finally {
            self::$active = $previous;
            $loop->idleFibers = [];
        }
    }

    /**
     * @var \SplQueue<Task|Suspension|(\Closure(): void)>
     */
    private readonly \SplQueue $queue;

    private readonly Context $poll;

    /**
     * @var list<\Fiber<Task|self, Task, void, mixed>>
     */
    private array $idleFibers = [];

    private int $streamCount = 0;

    private function __construct(
        private readonly Clock $clock,
        private readonly ?Randomizer $randomizer = null,
    ) {
        $this->queue = new \SplQueue();
        $this->poll = new Context();
    }

    public function now(): Duration
    {
        return $this->clock->now();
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

        $this->shuffleReadyWaits($ready);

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

    private function shuffleReadyWaits(int $ready): void
    {
        if ($this->randomizer === null || $ready < 2) {
            return;
        }

        $wakes = [];

        foreach ($this->queue as $work) {
            if ($work instanceof Suspension) {
                $wakes[] = $work;
            }
        }

        if (\count($wakes) < 2) {
            return;
        }

        $wakes = $this->randomizer->shuffleArray($wakes);

        for ($i = 0; $i < $ready; ++$i) {
            $work = $this->queue->dequeue();

            if ($work instanceof Suspension) {
                $work = array_pop($wakes);
                \assert($work !== null);
            }

            $this->queue->enqueue($work);
        }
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
        $jump = $this->clock->isVirtual ? $timeout : null;

        if ($jump !== null) {
            $timeout = ZERO;
        }

        if ($this->streamCount > 0 || $timeout === null || $timeout > ZERO) {
            foreach ($this->poll->wait($timeout) as $watcher) {
                if ($watcher->isActive()) {
                    $jump = null;
                    /** @phpstan-ignore callable.nonCallable */
                    $watcher->getData()();
                }
            }
        }

        if ($jump !== null) {
            $this->clock->advance($jump);
        }

        $this->clock->fireExpired();
    }
}
