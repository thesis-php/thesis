<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Thesis\AsyncX\Internal\Loop\Clock;
use Thesis\AsyncX\Internal\Loop\StreamSubscription;
use Time\Duration;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class Loop
{
    private const int MAX_IDLE_FIBERS = 256;

    public static function get(): self
    {
        /** @var self */
        static $loop = new self();

        return $loop;
    }

    /**
     * @var \SplQueue<callable(): void>
     */
    private readonly \SplQueue $queue;

    /**
     * @var list<\Fiber<null, callable(): void, mixed, void>>
     */
    private array $idleFibers = [];

    private readonly Context $poll;

    private readonly Clock $clock;

    private int $streamCount = 0;

    private function __construct()
    {
        $this->queue = new \SplQueue();
        $this->poll = new Context();
        $this->clock = new Clock();
    }

    /**
     * @param callable(): void $callback
     */
    public function queue(callable $callback): void
    {
        $this->queue->enqueue($callback);
    }

    /**
     * @param callable(): void $task
     */
    public function startTask(callable $task): void
    {
        $this->queue(function () use ($task) {
            $fiber = array_pop($this->idleFibers);

            if ($fiber !== null) {
                $fiber->resume($task);

                return;
            }

            new \Fiber(function (callable $task) {
                while (true) {
                    $task();
                    unset($task);

                    if (\count($this->idleFibers) >= self::MAX_IDLE_FIBERS) {
                        return;
                    }

                    /** @var \Fiber<null, callable(): void, mixed, void> */
                    $worker = \Fiber::getCurrent();
                    $this->idleFibers[] = $worker;
                    unset($worker);

                    /** @var callable(): void $task */
                    $task = \Fiber::suspend();
                }
            })->start($task);
        });
    }

    /**
     * @param resource $stream
     * @param non-empty-list<Event> $events
     * @param callable(): void $callback
     */
    public function watchStream(mixed $stream, array $events, callable $callback): Cancel
    {
        $watcher = $this->poll->add(
            handle: new \StreamPollHandle($stream),
            events: $events,
            data: $callback,
        );
        ++$this->streamCount;

        return new StreamSubscription($watcher, $this->streamCount);
    }

    /**
     * @param callable(): void $callback
     */
    public function delay(Duration $duration, callable $callback): Cancel
    {
        return $this->clock->add($duration, $callback);
    }

    public function tick(): void
    {
        $this->runReady();
        $this->poll(ZERO);
    }

    /**
     * @param callable(): bool $until false on entry, true when the wait is complete
     */
    public function run(callable $until): void
    {
        do {
            $this->runReady();

            $timeout = ZERO;

            if (!$until() && $this->queue->isEmpty()) {
                $timeout = $this->clock->tillNext();

                if ($timeout === null && $this->streamCount === 0) {
                    throw new \LogicException('The loop has no work that can complete the wait.');
                }
            }

            $this->poll($timeout);
        } while (!$until());
    }

    private function runReady(): void
    {
        $ready = $this->queue->count();

        for ($i = 0; $i < $ready && !$this->queue->isEmpty(); ++$i) {
            $this->queue->dequeue()();
        }
    }

    private function poll(?Duration $timeout): void
    {
        if ($this->streamCount === 0 && $this->clock->pending === 0) {
            return;
        }

        foreach ($this->poll->wait($timeout) as $watcher) {
            if ($watcher->isActive()) {
                /** @phpstan-ignore callable.nonCallable */
                $watcher->getData()();
            }
        }

        $now = Clock::now();

        while (null !== $callback = $this->clock->expired($now)) {
            $callback();
        }
    }
}
