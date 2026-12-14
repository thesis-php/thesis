<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Thesis\Async\Deadlock;
use Thesis\Async\Internal\Loop\Clock;
use Thesis\Async\Internal\Loop\Signals;
use Thesis\Async\Internal\Loop\Streams;
use Thesis\Async\Internal\Loop\Timers;
use Time\Duration;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 */
final class Loop
{
    public static function get(): self
    {
        /** @var self */
        static $loop = new self();

        return $loop;
    }

    /**
     * @var non-empty-string
     */
    public private(set) string $tickId = 'a';
    private const int MAX_IDLE_WORKERS = 128;

    /**
     * @var list<\Fiber<Task, Task, void, mixed>>
     */
    private static array $idleWorkers = [];

    private readonly Timers $timers;

    private readonly Context $poll;

    private readonly Streams $streams;

    private readonly Signals $signals;

    private bool $hasPollWatchers {
        get => !$this->streams->isEmpty || !$this->signals->isEmpty;
    }

    private readonly Clock $clock;

    /**
     * @var \SplQueue<Task|Suspension|(\Closure(): void)>
     */
    private \SplQueue $queue;

    private ?Randomizer $randomizer = null;

    private function __construct()
    {
        $this->clock = new Clock();
        $this->poll = new Context();
        $this->signals = new Signals($this->poll);
        $this->streams = new Streams($this->poll);
        $this->queue = new \SplQueue();
        $this->timers = new Timers();
    }

    public function now(): Duration
    {
        return $this->clock->now;
    }

    public function block(Duration $duration): void
    {
        if ($duration < ZERO_DURATION) {
            throw new \ValueError('block() requires a non-negative duration.');
        }

        $this->clock->block($duration);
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
     * @return string the registration ID
     */
    public function scheduleAfter(Duration $duration, \Closure|Suspension $onExpiry, bool $referenced = true): string
    {
        $now = $this->clock->now;
        // Adding zero yields the same deadline.
        // @infection-ignore LessThanOrEqualTo
        $deadline = $duration <= ZERO_DURATION ? $now : $now->add($duration);

        return $this->timers->add($deadline, $onExpiry, $referenced);
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     */
    public function scheduleAt(Duration $deadline, \Closure|Suspension $onExpiry): string
    {
        return $this->timers->add($deadline, $onExpiry);
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function watchStream(
        mixed $stream,
        Event $event,
        Suspension|\Closure $waiter,
        bool $unbuffered = false,
    ): string {
        return $this->streams->add($stream, $event, $waiter, $unbuffered);
    }

    /**
     * @param positive-int $signal
     * @param \Closure(int): void $handler
     */
    public function watchSignal(int $signal, \Closure $handler): string
    {
        return $this->signals->add($signal, $handler);
    }

    public function cancel(string $id): bool
    {
        return $this->timers->cancel($id) || $this->streams->cancel($id) || $this->signals->cancel($id);
    }

    /**
     * Outside a task, or when joining cleanup, cancellation cannot interrupt the wait.
     */
    public function waitFor(Suspension $suspension): void
    {
        $suspension->suspend();
    }

    public function tick(): void
    {
        $this->runUntil(static fn() => true);
    }

    /**
     * Runs at least one tick and propagates any failure to the caller.
     *
     * @param Task|(\Closure(): bool) $until
     */
    public function runUntil(Task|\Closure $until): void
    {
        try {
            do {
                $this->tickId = str_increment($this->tickId);
                $this->runReady();

                $wait = $this->queue->isEmpty() && !($until instanceof Task ? $until->isDone : $until());

                if ($wait || $this->hasPollWatchers || $this->timers->hasEntries) {
                    $this->poll($wait);
                }
            } while (!($until instanceof Task ? $until->isDone : $until()));
        } finally {
            $this->streams->flush();
        }
    }

    /**
     * @template T
     * @param callable(): T $body
     * @return T
     */
    public function virtualTime(callable $body): mixed
    {
        return $this->clock->virtualTime($body);
    }

    /**
     * @template T
     * @param callable(): T $body
     * @return T
     */
    public function randomizeSchedule(callable $body, int $seed): mixed
    {
        if ($this->randomizer !== null) {
            throw new \LogicException('A randomized schedule is already active.');
        }

        $this->randomizer = new Randomizer(new Xoshiro256StarStar($seed));

        try {
            return $body();
        } finally {
            $this->randomizer = null;
        }
    }

    private int $remaining = 0;
    private static ?\Fiber $runner = null;

    private function runReady(): void
    {
        $ready = $this->queue->count();

        // Shuffling one item leaves its position and the randomizer state unchanged.
        if (/* @infection-ignore GreaterThan */ $ready > 1 && $this->randomizer !== null) {
            /** @var \SplQueue<Task|Suspension|(\Closure(): void)> */
            $shuffled = new \SplQueue();

            foreach ($this->randomizer->shuffleArray(iterator_to_array($this->queue)) as $item) {
                $shuffled->enqueue($item);
            }
            $this->queue = $shuffled;
            unset($item, $shuffled);
        }

        $outer = $this->remaining;
        $this->remaining = $ready;
        try {
            while ($this->remaining > 0 && !$this->queue->isEmpty()) {
                --$this->remaining;
                if ($this->queue->bottom() instanceof Task) {
                    self::runTask($this->queue->dequeue());
                } else {
                    $work = $this->queue->dequeue();
                    if ($work instanceof Suspension) {
                        $work->resumeFiber();
                    } else {
                        $work();
                    }
                    unset($work);
                }
            }
        } finally {
            $this->remaining = $outer;
        }
    }

    private function pull(): ?Task
    {
        if (self::$runner !== \Fiber::getCurrent() || $this->remaining === 0 || $this->queue->isEmpty() || !$this->queue->bottom() instanceof Task) {
            return null;
        }
        --$this->remaining;
        return $this->queue->dequeue();
    }

    private static function runTask(Task $task): void
    {
        $outer = self::$runner;
        try {
            $worker = array_pop(self::$idleWorkers);
            if ($worker === null) {
                static $work = self::work(...);
                self::$runner = new \Fiber($work);
                self::$runner->start($task);
            } else {
                self::$runner = $worker;
                $worker->resume($task);
            }
        } finally {
            self::$runner = $outer;
        }
    }

    private static function work(Task $task): void
    {
        while (true) {
            $task->run();
            unset($task);

            $task = LOOP->pull();
            if ($task !== null) {
                continue;
            }

            if (\count(self::$idleWorkers) >= self::MAX_IDLE_WORKERS) {
                return;
            }

            /** @var \Fiber<Task, Task, void, mixed> */
            $worker = \Fiber::getCurrent();
            self::$idleWorkers[] = $worker;
            unset($worker);

            /** @var Task */
            $task = \Fiber::suspend();
        }
    }

    private function poll(bool $wait): void
    {
        $this->streams->flush();

        if (!$wait) {
            $this->pollEvents(ZERO_DURATION);
        } elseif (!$this->timers->hasReferenced && !$this->hasPollWatchers) {
            throw Deadlock::inLoop();
        } elseif (($deadline = $this->timers->nextDeadline()) !== null) {
            if ($this->clock->isVirtual) {
                if (!$this->pollEvents(ZERO_DURATION)) {
                    $this->clock->advanceTo($deadline);
                }
            } else {
                $this->pollEvents(max(ZERO_DURATION, $deadline->sub($this->clock->now)));
            }
        } else {
            $this->pollEvents(null);
        }

        if ($this->timers->hasEntries) {
            $this->timers->runDue($this->clock->now);
        }
    }

    /**
     * @return bool whether a watcher was ready or a signal was dispatched
     */
    private function pollEvents(?Duration $timeout): bool
    {
        // Polling an empty context with zero timeout also returns no events.
        // @infection-ignore LessThanOrEqualTo, NotIdentical, LogicalAndAllSubExprNegation
        if ($timeout !== null && $timeout <= ZERO_DURATION && !$this->hasPollWatchers) {
            // An empty non-blocking poll gives the same result.
            // @infection-ignore ReturnRemoval
            return false;
        }

        try {
            $ready = $this->poll->wait($this->signals->limitTimeout($timeout));
        } catch (FailedPollWaitException $error) {
            if ($error->getCode() !== $error::ERROR_INTERRUPTED) {
                throw $error;
            }

            $ready = [];
        }

        $eventReady = false;
        $signalReady = false;

        foreach ($ready as $watcher) {
            if ($watcher->isActive()) {
                $eventReady = true;

                $streamId = $watcher->getData();

                if ($streamId === null) {
                    $signalReady = true;

                    continue;
                }

                \assert(\is_int($streamId));
                $this->streams->wakeReady($streamId);
            }
        }

        return $this->signals->dispatch($signalReady) || $eventReady;
    }

    private function __clone() {}
}
