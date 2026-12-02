<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Io\Poll\PollException;
use Io\Poll\Watcher;
use Thesis\AsyncX\Deadlock;
use Thesis\AsyncX\Internal\Loop\ShuffledQueue;
use Thesis\AsyncX\Internal\Loop\SignalHandlers;
use Thesis\AsyncX\Internal\Loop\StreamWatchers;
use Thesis\AsyncX\Internal\Loop\TimerQueue;
use Thesis\AsyncX\Internal\Loop\VirtualClock;
use Thesis\AsyncX\Internal\Loop\WatchedStream;
use Thesis\AsyncX\Internal\Loop\WorkerPool;
use Time\Duration;
use function Thesis\Time\monotonicTime;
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
                $loop->release();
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

    private ?Deadlock $reportedDeadlock = null;

    private ?Context $poll = null;

    public private(set) bool $isReleased = false;

    /**
     * @var ?\Fiber<*, *, *, *>
     */
    private ?\Fiber $root = null;

    private ?StreamWatchers $streams = null;

    private readonly TimerQueue $timers;

    private ?SignalHandlers $signals = null;

    private bool $hasPollWatchers {
        get => $this->streams?->isEmpty === false || $this->signals?->isEmpty === false;
    }

    private readonly WorkerPool $workers;

    /**
     * @param \SplQueue<Task|Suspension|(\Closure(): void)>|ShuffledQueue $queue
     */
    private function __construct(
        private readonly ?VirtualClock $virtualClock,
        private readonly \SplQueue|ShuffledQueue $queue,
    ) {
        $this->timers = new TimerQueue();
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
        $this->ensureActive();

        $this->queue->enqueue($work);
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return \Closure(): void cancels the timer
     */
    public function watchTimer(Duration $duration, \Closure|Suspension $onExpiry): \Closure
    {
        $this->ensureActive();

        $now = $this->now();
        $deadline = $duration <= ZERO ? $now : $now->add($duration);

        return $this->timers->add($deadline, $onExpiry);
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function watchStream(mixed $stream, Event $event, Suspension|\Closure $waiter): void
    {
        $this->ensureActive();

        $this->streams ??= new StreamWatchers($this->poll ??= new Context());
        $this->streams->add($stream, $event, $waiter);
    }

    /**
     * @param resource $stream
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function unwatchStream(mixed $stream, Suspension|\Closure $waiter): void
    {
        $this->streams?->remove($stream, $waiter);
    }

    /**
     * @param positive-int $signal
     * @param \Closure(int): void $handler
     */
    public function watchSignal(int $signal, \Closure $handler): void
    {
        $this->ensureActive();

        $this->signals ??= new SignalHandlers($this->poll ??= new Context());
        $this->signals->add($signal, $handler);
    }

    /**
     * @param positive-int $signal
     */
    public function unwatchSignal(int $signal, int $id): void
    {
        $this->signals?->remove($signal, $id);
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
        $failure = $this->tryRunUntil($isFinished);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Runs at least one tick. Returns null when the condition holds, or the deadlock or native poll failure
     * that stopped this run. Callback exceptions propagate so a cleanup join can retry after a signal handler throws.
     *
     * @param \Closure(): bool $isFinished
     */
    public function tryRunUntil(\Closure $isFinished): ?\Throwable
    {
        try {
            try {
                do {
                    $this->currentTick = str_increment($this->currentTick);
                    $this->runReady();

                    $wait = $this->queue->isEmpty() && !$isFinished();

                    if ($wait || $this->hasPollWatchers || $this->timers->hasEntries) {
                        $failure = $this->poll($wait);
                        if ($failure !== null) {
                            return $failure;
                        }
                    }
                } while (!$isFinished());
            } finally {
                $this->streams?->flush();
            }
        } catch (PollException $error) {
            return self::nativePollFailure($error);
        }

        return null;
    }

    public function isReportingDeadlock(\Throwable $error): bool
    {
        return $this->reportedDeadlock === $error && $this->root === \Fiber::getCurrent();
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

    private function poll(bool $wait): ?\Throwable
    {
        $this->streams?->flush();

        $timeout = ZERO;
        $jump = null;
        $signalReady = false;

        if ($wait) {
            $deadline = $this->timers->nextDeadline();

            if ($deadline === null) {
                if (!$this->hasPollWatchers) {
                    return $this->reportDeadlock();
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
                foreach ($this->poll->wait($timeout) as $watcher) {
                    if ($watcher->isActive()) {
                        $jump = null;

                        if ($this->signals?->owns($watcher) === true) {
                            $signalReady = true;

                            continue;
                        }

                        $this->streams?->wakeReady($watcher, $this);
                    }
                }
            } catch (PollException $error) {
                $failure = self::nativePollFailure($error);
                if ($failure !== null) {
                    return $failure;
                }
            }
        } elseif ($timeout !== null && $timeout > ZERO) {
            // After a signal interrupts sleep, the next tick checks the deadline again.
            if (time_nanosleep($timeout->seconds, $timeout->nanoseconds) === false) {
                throw new \RuntimeException('Could not wait for the next timer.');
            }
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

        return null;
    }

    private static function nativePollFailure(PollException $error): ?PollException
    {
        // A signal handler can rethrow a saved exception while a different loop is polling.
        /** @var \WeakMap<PollException, true> $reported */
        static $reported = new \WeakMap();

        $trace = $error->getTrace();
        $caller = $trace[1] ?? [];

        if (($caller['class'] ?? null) === WatchedStream::class) {
            $caller = $trace[2] ?? [];
        }

        if (!isset($reported[$error])
            && \in_array($trace[0]['class'] ?? null, [Context::class, Watcher::class], strict: true)
            && \in_array([$caller['class'] ?? null, $caller['function'] ?? null], [
                [self::class, 'poll'],
                [StreamWatchers::class, 'wakeReady'],
                [StreamWatchers::class, 'flush'],
            ], strict: true)
        ) {
            $reported[$error] = true;

            if ($error instanceof FailedPollWaitException
                && $error->getCode() === $error::ERROR_INTERRUPTED
                && $trace[0]['function'] === 'wait'
            ) {
                return null;
            }

            return $error;
        }

        throw $error;
    }

    private function reportDeadlock(): ?Deadlock
    {
        $error = Deadlock::inLoop($this, $this->root);

        if ($this->root?->isSuspended() === true) {
            $this->reportedDeadlock = $error;

            try {
                $this->root->throw($error);
            } finally {
                $this->reportedDeadlock = null;
            }

            return null;
        }

        return $error;
    }

    private function release(): void
    {
        $this->isReleased = true;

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

    private function ensureActive(): void
    {
        if ($this->isReleased) {
            throw new \LogicException('The event loop has been released.');
        }
    }
}
