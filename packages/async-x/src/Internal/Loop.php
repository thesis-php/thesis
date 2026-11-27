<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Time\Duration;
use function Thesis\Time\zero;

/**
 * @internal
 */
final class Loop
{
    private const int MAX_IDLE_FIBERS = 256;

    /**
     * @var \SplQueue<callable(): void>
     */
    private readonly \SplQueue $microtasks;

    /**
     * @var list<\Fiber<null, callable(): void, mixed, void>>
     */
    private array $idleFibers = [];

    private readonly Context $poll;

    private readonly Clock $clock;

    private int $streamCount = 0;

    public function __construct()
    {
        /** @var bool */
        static $created = false;

        if ($created) {
            throw new \LogicException();
        }

        $created = true;

        $this->microtasks = new \SplQueue();
        $this->poll = new Context();
        $this->clock = new Clock();
    }

    /**
     * @param callable(): void $microtask
     */
    public function queue(callable $microtask): void
    {
        $this->microtasks->enqueue($microtask);
    }

    /**
     * @param callable(): void $task
     */
    public function queueTask(callable $task): void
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
    public function onStream(mixed $stream, array $events, callable $callback): Cancel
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

    /**
     * @param callable(): bool $until false on entry, true when the wait is complete
     */
    public function run(callable $until): void
    {
        do {
            $ready = $this->microtasks->count();

            for ($i = 0; $i < $ready && !$this->microtasks->isEmpty(); ++$i) {
                $this->microtasks->dequeue()();
            }

            if ($until()) {
                return;
            }

            $timeout = $this->microtasks->isEmpty() ? $this->clock->tillNext() : zero();

            if ($timeout === null && $this->streamCount === 0) {
                throw new \LogicException('The loop has no work that can complete the wait.');
            }

            foreach ($this->poll->wait($timeout) as $watcher) {
                if ($watcher->isActive()) {
                    /** @phpstan-ignore callable.nonCallable */
                    $watcher->getData()();
                }
            }

            $now = $this->clock->now();

            while (null !== $callback = $this->clock->expired($now)) {
                $callback();
            }
        } while (!$until());
    }
}
