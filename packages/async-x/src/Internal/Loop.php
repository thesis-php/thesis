<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Io\Poll\PollException;
use Io\Poll\Watcher;
use Thesis\AsyncX\Deadlock;
use Thesis\AsyncX\Internal\Loop\ShuffledQueue;
use Thesis\AsyncX\Internal\Loop\SignalHandlers;
use Thesis\AsyncX\Internal\Loop\TimerQueue;
use Thesis\AsyncX\Internal\Loop\VirtualClock;
use Thesis\AsyncX\Internal\Loop\WatchedStream;
use Time\Duration;
use function Thesis\Time\monotonicTime;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class Loop
{
    private const int MAX_IDLE_FIBERS = 128;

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

    private ?Context $poll;

    /**
     * @var ?\Fiber<*, *, *, *>
     */
    private ?\Fiber $root = null;

    /**
     * @var array<int, WatchedStream>
     */
    private array $streams = [];

    /**
     * @var array<int, WatchedStream>
     */
    private array $pendingStreamUpdates = [];

    private readonly TimerQueue $timers;

    private ?SignalHandlers $signals;

    /**
     * @var array<int, \Fiber<Task|self, Task, void, mixed>>
     */
    private array $idleFibers = [];

    /**
     * @param \SplQueue<Task|Suspension|(\Closure(): void)>|ShuffledQueue $queue
     */
    private function __construct(
        private readonly ?VirtualClock $virtualClock,
        private readonly \SplQueue|ShuffledQueue $queue,
    ) {
        $this->poll = new Context();
        $this->signals = new SignalHandlers($this->poll);
        $this->timers = new TimerQueue();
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
        $this->queue->enqueue($work);
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return \Closure(): void cancels the timer
     */
    public function watchTimer(Duration $duration, \Closure|Suspension $onExpiry): \Closure
    {
        return $this->timers->add($this->now()->add(max($duration, ZERO)), $onExpiry);
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function watchStream(mixed $stream, Event $event, Suspension|\Closure $waiter): void
    {
        $poll = $this->pollContext();

        if ($event === Event::ReadHangUp && $poll->getBackend() !== Backend::Epoll) {
            $event = Event::Read;
        }

        $id = get_resource_id($stream);
        $registration = $this->streams[$id] ??= new WatchedStream($poll, $stream, $event);
        $registration->add($event, $waiter);
    }

    /**
     * @param resource $stream
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function unwatchStream(mixed $stream, Suspension|\Closure $waiter): void
    {
        $id = get_resource_id($stream);

        $registration = $this->streams[$id] ?? null;

        if ($registration === null || !$registration->remove($waiter)) {
            return;
        }

        if (!isset($this->pendingStreamUpdates[$id]) && !$registration->update()) {
            unset($this->streams[$id]);
        }
    }

    /**
     * @param positive-int $signal
     * @param \Closure(int): void $handler
     */
    public function onSignal(int $signal, \Closure $handler): void
    {
        $signals = $this->signals ?? throw new \LogicException('The event loop has been released.');
        $signals->add($signal, $handler);
    }

    /**
     * @param positive-int $signal
     */
    public function offSignal(int $signal, int $id): void
    {
        $this->signals?->remove($signal, $id);
    }

    public function tick(): void
    {
        $this->runUntil(static fn() => true);
    }

    /**
     * @param \Closure(): bool $isFinished
     */
    public function runUntil(\Closure $isFinished, ?Suspension $suspension = null): void
    {
        try {
            do {
                $this->currentTick = str_increment($this->currentTick);
                $this->runReady();

                $wait = $this->queue->isEmpty() && !$isFinished();

                if ($wait
                    || $this->signals?->watcher !== null
                    || $this->streams !== []
                    || !$this->timers->isEmpty
                    || $this->pendingStreamUpdates !== []
                ) {
                    $this->poll($wait, $suspension);
                }
            } while (!$isFinished());
        } finally {
            if ($this->pendingStreamUpdates !== []) {
                $this->updateStreams($suspension);
            }
        }
    }

    private function updateStreams(?Suspension $suspension): void
    {
        try {
            foreach ($this->pendingStreamUpdates as $id => $stream) {
                if (!$stream->update()) {
                    unset($this->streams[$id]);
                }
            }

            $this->pendingStreamUpdates = [];
        } catch (PollException $error) {
            self::reportPollFailure($error, $suspension);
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
            $id = spl_object_id(\Fiber::getCurrent() ?? throw new \LogicException());

            while (true) {
                $task->run();
                unset($task);

                if ($loop->poll === null || \count($loop->idleFibers) >= self::MAX_IDLE_FIBERS) {
                    return;
                }

                /** @var \Fiber<Task|self, Task, void, mixed> */
                $fiber = \Fiber::getCurrent();
                $loop->idleFibers[$id] = $fiber;
                unset($fiber);

                try {
                    do {
                        unset($task);
                        /** @var Task $task */
                        $task = \Fiber::suspend();
                        // @phpstan-ignore isset.offset (The loop checks out the worker before resuming it.)
                    } while (isset($loop->idleFibers[$id]));

                    // @phpstan-ignore identical.alwaysFalse (A virtual run can release the loop while the worker is idle.)
                    if ($loop->poll === null) {
                        return;
                    }
                } catch (\Throwable $error) {
                    unset($loop->idleFibers[$id]);

                    throw $error;
                }
            }
        })->start($task, $this);
    }

    private function pollContext(): Context
    {
        return $this->poll ?? throw new \LogicException('The event loop has been released.');
    }

    private function poll(bool $wait, ?Suspension $suspension): void
    {
        if ($this->pendingStreamUpdates !== []) {
            $this->updateStreams($suspension);
        }

        $timeout = ZERO;
        $jump = null;
        $signalReady = false;

        if ($wait) {
            $deadline = $this->timers->nextDeadline();

            if ($deadline === null) {
                if ($this->streams === [] && $this->signals?->watcher === null) {
                    $this->reportDeadlock($suspension);

                    return;
                }

                $timeout = null;
            } elseif ($this->virtualClock !== null) {
                $jump = $deadline;
            } else {
                $timeout = max(ZERO, $deadline->sub($this->now()));
            }
        }

        if ($this->signals?->watcher !== null) {
            $timeout = SignalHandlers::limitTimeout($timeout);
        }

        if ($this->signals?->watcher !== null || $this->streams !== [] || $timeout === null || $timeout > ZERO) {
            try {
                foreach ($this->pollContext()->wait($timeout) as $watcher) {
                    if ($watcher->isActive()) {
                        $jump = null;

                        if ($watcher === $this->signals?->watcher) {
                            $signalReady = true;

                            continue;
                        }

                        $id = $watcher->getData();
                        \assert(\is_int($id) && isset($this->streams[$id]));

                        $registration = $this->streams[$id];
                        $registration->wakeReady($this);
                        $this->pendingStreamUpdates[$id] = $registration;
                    }
                }
            } catch (PollException $error) {
                self::reportPollFailure($error, $suspension);
            }
        }

        if ($this->signals?->dispatch($signalReady) === true) {
            $jump = null;
        }

        if ($jump !== null) {
            $this->virtualClock?->jumpTo($jump);
        }

        if (!$this->timers->isEmpty) {
            $this->timers->runDue($this->now());
        }
    }

    private static function reportPollFailure(PollException $error, ?Suspension $suspension): void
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
            && ($caller['class'] ?? null) === self::class
            && \in_array($caller['function'], ['poll', 'updateStreams'], strict: true)
        ) {
            $reported[$error] = true;

            if ($error instanceof FailedPollWaitException
                && $error->getCode() === $error::ERROR_INTERRUPTED
                && $trace[0]['function'] === 'wait'
            ) {
                return;
            }

            $suspension?->fail($error);
        }

        throw $error;
    }

    public function isReportingDeadlock(\Throwable $error): bool
    {
        return $this->reportedDeadlock === $error && $this->root === \Fiber::getCurrent();
    }

    private function reportDeadlock(?Suspension $suspension): void
    {
        $error = Deadlock::inLoop($this, $this->root);

        if ($this->root?->isSuspended() === true) {
            $this->reportedDeadlock = $error;

            try {
                $this->root->throw($error);
            } finally {
                $this->reportedDeadlock = null;
            }

            return;
        }

        $suspension?->fail($error);

        throw $error;
    }

    private function release(): void
    {
        foreach ($this->streams as $registration) {
            if ($registration->watcher->isActive()) {
                $registration->watcher->remove();
            }
        }

        $signals = $this->signals;
        $this->signals = null;
        $this->poll = null;

        try {
            $signals?->clear();
        } finally {
            $this->streams = [];

            foreach (TASKS as $fiber => $task) {
                if ($task->belongsTo($this)) {
                    TASKS->offsetUnset($fiber);
                }
            }

            $this->timers->clear();

            while (!$this->queue->isEmpty()) {
                $this->queue->dequeue();
            }

            $this->idleFibers = [];
            $this->root = null;
        }
    }
}
