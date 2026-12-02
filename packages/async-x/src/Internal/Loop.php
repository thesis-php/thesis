<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Thesis\AsyncX\Deadlock;
use Thesis\AsyncX\Internal\Loop\ShuffledQueue;
use Thesis\AsyncX\Internal\Loop\Signals;
use Thesis\AsyncX\Internal\Loop\Streams;
use Thesis\AsyncX\Internal\Loop\Timers;
use Thesis\AsyncX\Internal\Loop\VirtualClock;
use Thesis\AsyncX\Internal\Loop\WorkerPool;
use Time\Duration;
use function Thesis\Time\monotonicTime;
use function Thesis\Time\sleepUntilSignal;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class Loop
{
    /**
     * @var non-empty-string
     */
    public private(set) string $currentTick = 'a';

    private static ?self $active = null;

    public static function get(): self
    {
        return self::$active ??= new self(
            virtualClock: null,
            queue: self::fifoQueue(),
        );
    }

    /**
     * @template T
     * @param \Closure(): T $body
     * @return T
     */
    public static function virtualTime(\Closure $body, ?int $seed, Duration $start): mixed
    {
        $previous = self::$active;
        $loop = new self(
            virtualClock: new VirtualClock($start),
            queue: $seed === null ? self::fifoQueue() : new ShuffledQueue($seed),
        );
        $fiber = $loop->root = new \Fiber($body);
        self::$active = $loop;

        try {
            inheritScopedValues($fiber);
            $fiber->start();

            if (!$fiber->isTerminated()) {
                $loop->runUntil($fiber->isTerminated(...));
            }

            return $fiber->getReturn();
        } finally {
            try {
                SCOPED_VALUES->offsetUnset($fiber);
                $loop->close();
            } finally {
                self::$active = $previous;
            }
        }
    }

    /**
     * @return \SplQueue<Task|Suspension|(\Closure(): void)>
     */
    private static function fifoQueue(): \SplQueue
    {
        /** @var \SplQueue<Task|Suspension|(\Closure(): void)> */
        return new \SplQueue();
    }

    /**
     * @var ?\Fiber<*, *, *, *>
     */
    private ?\Fiber $root = null;

    private readonly WorkerPool $workers;

    private readonly Timers $timers;

    private ?Context $poll = null;

    private ?Streams $streams = null;

    private ?Signals $signals = null;

    public private(set) bool $isClosed = false;

    private bool $hasPollWatchers {
        get => $this->streams?->isEmpty === false || $this->signals?->isEmpty === false;
    }

    /**
     * @param \SplQueue<Task|Suspension|(\Closure(): void)>|ShuffledQueue $queue
     */
    private function __construct(
        private readonly ?VirtualClock $virtualClock,
        private readonly \SplQueue|ShuffledQueue $queue,
    ) {
        $this->timers = new Timers();
        $this->workers = new WorkerPool();
    }

    public function now(): Duration
    {
        return $this->virtualClock->now ?? monotonicTime();
    }

    public function burnCpu(Duration $duration): void
    {
        if ($duration < ZERO) {
            throw new \ValueError('burnCpu() requires a non-negative duration.');
        }

        $end = $this->now()->add($duration);

        if ($this->virtualClock !== null) {
            $this->virtualClock->jumpTo($end);

            return;
        }

        while (monotonicTime() < $end) {
            // Keep the current task on the CPU until the duration has passed.
        }
    }

    /**
     * @param Task|Suspension|(\Closure(): void) $work
     */
    public function queue(Task|Suspension|\Closure $work): void
    {
        $this->ensureOpen();

        $this->queue->enqueue($work);
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return string the registration ID
     */
    public function watchTimer(Duration $duration, \Closure|Suspension $onExpiry): string
    {
        $this->ensureOpen();

        $now = $this->now();
        $deadline = $duration <= ZERO ? $now : $now->add($duration);

        return $this->timers->add($deadline, $onExpiry);
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function watchStream(mixed $stream, Event $event, Suspension|\Closure $waiter): string
    {
        $this->ensureOpen();

        $this->streams ??= new Streams($this->poll ??= new Context());

        return $this->streams->add($stream, $event, $waiter);
    }

    /**
     * @param positive-int $signal
     * @param \Closure(int): void $handler
     */
    public function watchSignal(int $signal, \Closure $handler): string
    {
        $this->ensureOpen();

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
                $this->currentTick = str_increment($this->currentTick);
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

    private function runReady(): void
    {
        $ready = $this->queue->count();

        if ($ready === 0) {
            return;
        }

        if ($this->queue instanceof ShuffledQueue) {
            $this->queue->shuffle();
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

        $timeout = ZERO;
        $jump = null;
        $signalReady = false;

        if ($wait) {
            $deadline = $this->timers->nextDeadline();

            if ($deadline === null) {
                if (!$this->hasPollWatchers) {
                    $this->reportDeadlock();

                    return;
                }

                $timeout = null;
            } elseif ($this->virtualClock !== null) {
                $jump = $deadline;
            } else {
                $timeout = max(ZERO, $deadline->sub($this->now()));
            }
        }

        $timeout = $this->signals?->limitTimeout($timeout) ?? $timeout;

        if ($this->poll !== null && ($this->hasPollWatchers || $timeout === null || $timeout > ZERO)) {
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
                    $jump = null;

                    if ($this->signals?->owns($watcher) === true) {
                        $signalReady = true;

                        continue;
                    }

                    $this->streams?->wakeReady($watcher, $this);
                }
            }
        } elseif ($timeout !== null && $timeout > ZERO) {
            // After a signal interrupts sleep, the next tick checks the deadline again.
            sleepUntilSignal($timeout);
        }

        if ($this->signals?->dispatch($signalReady) === true) {
            $jump = null;
        }

        if ($jump !== null) {
            $this->virtualClock?->jumpTo($jump);
        }

        if ($this->timers->hasEntries) {
            $this->timers->runDue($this->now());
        }
    }

    private function reportDeadlock(): void
    {
        $error = Deadlock::inLoop($this, $this->root);

        if ($this->root?->isSuspended() === true) {
            $this->root->throw($error);

            return;
        }

        throw $error;
    }

    private function close(): void
    {
        $this->isClosed = true;

        // Keep this first: if a later destructor throws, the process must already have its previous signal handlers
        // and async signal mode back.
        $this->signals?->clear();
        $this->signals = null;
        $this->workers->close();
        $this->streams?->clear();
        $this->streams = null;
        $this->poll = null;
        $this->timers->clear();
        $this->root = null;

        foreach (TASKS as $fiber => $task) {
            if ($task->belongsTo($this)) {
                TASKS->offsetUnset($fiber);
            }
        }

        while (!$this->queue->isEmpty()) {
            $this->queue->dequeue();
        }
    }

    private function ensureOpen(): void
    {
        if ($this->isClosed) {
            throw new \LogicException('The event loop is closed.');
        }
    }
}
