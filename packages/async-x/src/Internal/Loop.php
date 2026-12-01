<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Thesis\AsyncX\Deadlock;
use Thesis\AsyncX\Internal\Loop\ShuffledQueue;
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
        self::$active = $loop;

        try {
            $fiber = $loop->root = new \Fiber($body);
            $fiber->start();

            if (!$fiber->isTerminated()) {
                $loop->runUntil($fiber->isTerminated(...));
            }

            return $fiber->getReturn();
        } finally {
            try {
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

    /**
     * @var ?\WeakReference<Deadlock>
     */
    public private(set) ?\WeakReference $reportedDeadlock = null;

    private Context $poll;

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
     */
    public function watchReadable(mixed $stream, Suspension $suspension): void
    {
        $this->stream($stream, Event::Read)->addReader($suspension);
    }

    /**
     * @param resource $stream
     */
    public function watchWritable(mixed $stream, Suspension $suspension): void
    {
        $this->stream($stream, Event::Write)->addWriter($suspension);
    }

    /**
     * @param resource $stream
     */
    private function stream(mixed $stream, Event $firstEvent): WatchedStream
    {
        return $this->streams[get_resource_id($stream)] ??= new WatchedStream($this->poll, $stream, $firstEvent);
    }

    /**
     * @param resource $stream
     */
    public function unwatchStream(mixed $stream, Suspension $suspension): void
    {
        $id = get_resource_id($stream);

        $registration = $this->streams[$id] ?? null;

        if ($registration === null || !$registration->remove($suspension)) {
            return;
        }

        if (!isset($this->pendingStreamUpdates[$id]) && !$registration->update()) {
            unset($this->streams[$id]);
        }
    }

    public function tick(): void
    {
        $this->runUntil(static fn() => true);
    }

    /**
     * @param \Closure(): bool $isFinished
     */
    public function runUntil(\Closure $isFinished): void
    {
        try {
            do {
                $this->runReady();
                $this->poll(wait: !$isFinished() && $this->queue->isEmpty());
            } while (!$isFinished());
        } finally {
            if ($this->pendingStreamUpdates !== []) {
                $this->updateStreams();
            }
        }
    }

    private function updateStreams(): void
    {
        foreach ($this->pendingStreamUpdates as $id => $stream) {
            if (!$stream->update()) {
                unset($this->streams[$id]);
            }
        }

        $this->pendingStreamUpdates = [];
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
            while (true) {
                $task->run();
                unset($task);

                if (!isset($loop->poll) || \count($loop->idleFibers) >= self::MAX_IDLE_FIBERS) {
                    return;
                }

                /** @var \Fiber<Task|self, Task, void, mixed> */
                $fiber = \Fiber::getCurrent();
                $id = spl_object_id($fiber);
                $loop->idleFibers[$id] = $fiber;
                unset($fiber);

                try {
                    do {
                        unset($task);
                        /** @var Task $task */
                        $task = \Fiber::suspend();
                        // @phpstan-ignore isset.offset (The loop checks out the worker before resuming it.)
                    } while (isset($loop->idleFibers[$id]));

                    // @phpstan-ignore isset.property (A virtual run can release the loop while the worker is idle.)
                    if (!isset($loop->poll)) {
                        return;
                    }
                } catch (\Throwable $error) {
                    unset($loop->idleFibers[$id]);

                    throw $error;
                }
            }
        })->start($task, $this);
    }

    private function poll(bool $wait): void
    {
        if ($this->pendingStreamUpdates !== []) {
            $this->updateStreams();
        }

        $timeout = ZERO;
        $jump = null;

        if ($wait) {
            $deadline = $this->timers->nextDeadline();

            if ($deadline === null) {
                if ($this->streams === []) {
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

        if ($this->streams !== [] || $timeout === null || $timeout > ZERO) {
            foreach ($this->poll->wait($timeout) as $watcher) {
                if ($watcher->isActive()) {
                    $jump = null;

                    $id = $watcher->getData();
                    \assert(\is_int($id) && isset($this->streams[$id]));

                    $registration = $this->streams[$id];
                    $registration->wakeReady();
                    $this->pendingStreamUpdates[$id] = $registration;
                }
            }
        }

        if ($jump !== null) {
            $this->virtualClock->jumpTo($jump);
        }

        $this->timers->runDue($this->now());
    }

    private function reportDeadlock(): void
    {
        $error = Deadlock::inLoop($this, $this->root);

        $this->reportedDeadlock = \WeakReference::create($error);

        if ($this->root?->isSuspended() === true) {
            $this->root->throw($error);

            return;
        }

        throw $error;
    }

    private function release(): void
    {
        foreach ($this->streams as $registration) {
            if ($registration->watcher->isActive()) {
                $registration->watcher->remove();
            }
        }

        $this->streams = [];
        unset($this->poll);

        foreach (CURRENT_TASK as $fiber => $task) {
            if ($task->belongsTo($this)) {
                CURRENT_TASK->offsetUnset($fiber);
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
