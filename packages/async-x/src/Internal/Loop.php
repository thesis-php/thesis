<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Thesis\AsyncX\Deadlock;
use Thesis\AsyncX\Internal\Loop\Clock;
use Thesis\AsyncX\Internal\Loop\Signals;
use Thesis\AsyncX\Internal\Loop\Streams;
use Thesis\AsyncX\Internal\Loop\Timers;
use Thesis\AsyncX\Internal\Loop\WorkerPool;
use Time\Duration;
use function Thesis\Time\sleepUntilSignal;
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

    private readonly WorkerPool $workers;

    private readonly Timers $timers;

    private ?Context $poll = null;

    private ?Streams $streams = null;

    private ?Signals $signals = null;

    private bool $hasPollWatchers {
        get => $this->streams?->isEmpty === false || $this->signals?->isEmpty === false;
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
        $this->queue = new \SplQueue();
        $this->timers = new Timers();
        $this->workers = new WorkerPool();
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
    public function watchTimer(Duration $duration, \Closure|Suspension $onExpiry): string
    {
        $now = $this->clock->now;
        $deadline = $duration <= ZERO_DURATION ? $now : $now->add($duration);

        return $this->timers->add($deadline, $onExpiry);
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function watchStream(mixed $stream, Event $event, Suspension|\Closure $waiter): string
    {
        $this->streams ??= new Streams($this->poll ??= new Context());

        return $this->streams->add($stream, $event, $waiter);
    }

    /**
     * @param positive-int $signal
     * @param \Closure(int): void $handler
     */
    public function watchSignal(int $signal, \Closure $handler): string
    {
        $this->signals ??= new Signals($this->poll ??= new Context());

        return $this->signals->add($signal, $handler);
    }

    public function cancel(string $id): bool
    {
        return $this->timers->cancel($id)
            || $this->streams?->cancel($id) === true
            || $this->signals?->cancel($id) === true;
    }

    public function tick(): void
    {
        $this->runUntil(static fn() => true);
    }

    /**
     * Runs at least one tick and propagates any failure to the caller.
     *
     * @param \Closure(): bool $isFinished
     */
    public function runUntil(\Closure $isFinished): void
    {
        try {
            do {
                $this->advanceTickId();
                $this->runReady();

                $wait = $this->queue->isEmpty() && !$isFinished();

                if ($wait || $this->hasPollWatchers || $this->timers->hasEntries) {
                    $this->poll($wait);
                }
            } while (!$isFinished());
        } finally {
            $this->streams?->flush();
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

    private function runReady(): void
    {
        $ready = $this->queue->count();

        if ($ready === 0) {
            return;
        }

        if ($ready > 1 && $this->randomizer !== null) {
            /** @var \SplQueue<Task|Suspension|(\Closure(): void)> */
            $shuffled = new \SplQueue();
            foreach ($this->randomizer->shuffleArray(iterator_to_array($this->queue, false)) as $item) {
                $shuffled->enqueue($item);
            }
            $this->queue = $shuffled;
            unset($item, $shuffled);
        }

        do {
            $work = $this->queue->dequeue();

            if ($work instanceof Task) {
                $this->workers->run($work);
            } elseif ($work instanceof Suspension) {
                $work->resumeFiber();
            } else {
                $work();
            }

            unset($work);
        } while (--$ready > 0 && !$this->queue->isEmpty());
    }

    private function poll(bool $wait): void
    {
        $this->streams?->flush();

        if (!$wait) {
            $this->pollEvents(ZERO_DURATION);
        } elseif (($deadline = $this->timers->nextDeadline()) !== null) {
            if ($this->clock->isVirtual) {
                if (!$this->pollEvents(ZERO_DURATION)) {
                    $this->clock->advanceTo($deadline);
                }
            } else {
                $this->pollEvents(max(ZERO_DURATION, $deadline->sub($this->clock->now)));
            }
        } elseif ($this->hasPollWatchers) {
            $this->pollEvents(null);
        } else {
            throw Deadlock::inLoop();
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
        $eventReady = false;
        $signalReady = false;
        $timeout = $this->signals?->limitTimeout($timeout) ?? $timeout;

        if ($this->poll !== null && ($this->hasPollWatchers || $timeout === null || $timeout > ZERO_DURATION)) {
            try {
                $ready = $this->poll->wait($timeout);
            } catch (FailedPollWaitException $error) {
                // A native signal handler can throw its own exception with the same code.
                if ($error->getCode() !== $error::ERROR_INTERRUPTED || $error->getFile() !== __FILE__) {
                    throw $error;
                }

                $ready = [];
            }

            foreach ($ready as $watcher) {
                if ($watcher->isActive()) {
                    $eventReady = true;

                    if ($this->signals?->owns($watcher) === true) {
                        $signalReady = true;

                        continue;
                    }

                    $this->streams?->wakeReady($watcher, $this);
                }
            }
        } elseif ($timeout !== null && $timeout > ZERO_DURATION) {
            // After a signal interrupts sleep, the next tick checks the deadline again.
            sleepUntilSignal($timeout);
        }

        return $this->signals?->dispatch($signalReady) === true || $eventReady;
    }

    private function advanceTickId(): void
    {
        $this->tickId = str_increment($this->tickId);
    }

    private function __clone() {}
}
