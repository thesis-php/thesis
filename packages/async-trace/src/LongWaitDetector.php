<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Async\Event\ObserverDetached;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Event\TaskResumed;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Async\Trace\Internal\Describe;
use Thesis\Async\Trace\Internal\Wait;
use Thesis\Dispatcher;
use Thesis\Dispatcher\Subscriber;
use Time\Duration;
use Time\TimeException;
use function Thesis\Async\now;
use function Thesis\Async\onTimer;
use function Thesis\Formatter\formatCallSite;
use const Thesis\Time\ZERO_DURATION;

/**
 * Reports each pending wait once when the loop reaches its threshold.
 *
 * @api
 */
final readonly class LongWaitDetector implements Subscriber
{
    /**
     * @var \WeakMap<Dispatcher, array<int, non-empty-string>>
     */
    private \WeakMap $tasks;

    /**
     * @var \WeakMap<Dispatcher, \ArrayObject<int, \Closure(): void>>
     */
    private \WeakMap $timers;

    public function __construct(
        private Duration $threshold,
    ) {
        $this->tasks = new \WeakMap();
        $this->timers = new \WeakMap();
    }

    public function listeners(): iterable
    {
        yield $this->onTaskCreated(...);
        yield $this->onTaskSuspended(...);
        yield $this->onTaskResumed(...);
        yield $this->onTaskEnded(...);
        yield $this->onObserverDetached(...);
    }

    private function onTaskCreated(TaskCreated $event, Dispatcher $dispatcher): void
    {
        $this->tasks[$dispatcher] ??= [];
        $this->tasks[$dispatcher][$event->taskId] = Describe::scope($event);
    }

    private function onTaskSuspended(TaskSuspended $event, Dispatcher $dispatcher): void
    {
        $timers = $this->timers[$dispatcher] ??= new \ArrayObject();

        if (isset($timers[$event->taskId])) {
            return;
        }

        $wait = new Wait(
            scope: $event->taskId,
            what: $this->tasks[$dispatcher][$event->taskId] ?? '#' . $event->taskId,
            at: $event->at,
            wait: $event->callSite === null ? 'a wait of unknown code' : formatCallSite($event->callSite),
        );
        // A listener before this one may have taken time: the wait may be overdue already.
        $left = max(ZERO_DURATION, $this->threshold)->sub(now()->sub($wait->at));
        $report = static function () use ($timers, $wait, $dispatcher) {
            unset($timers[$wait->scope]);
            $dispatcher->dispatch(new LongWait(
                scope: $wait->scope,
                what: $wait->what,
                at: $wait->at,
                duration: now()->sub($wait->at),
                wait: $wait->wait,
            ));
        };

        try {
            $timers[$wait->scope] = onTimer($left, $report, referenced: false);
        } catch (TimeException) {
            // The threshold lies beyond the range of the loop clock.
        }
    }

    private function onTaskResumed(TaskResumed $event, Dispatcher $dispatcher): void
    {
        $timers = $this->timers[$dispatcher] ?? null;
        $cancel = $timers[$event->taskId] ?? null;

        if ($cancel !== null) {
            unset($timers[$event->taskId]);
            $cancel();
        }
    }

    private function onTaskEnded(TaskEnded $event, Dispatcher $dispatcher): void
    {
        if (isset($this->tasks[$dispatcher])) {
            unset($this->tasks[$dispatcher][$event->taskId]);
        }
    }

    private function onObserverDetached(ObserverDetached $event, Dispatcher $dispatcher): void
    {
        foreach ($this->timers[$dispatcher] ?? [] as $cancel) {
            $cancel();
        }

        unset($this->timers[$dispatcher], $this->tasks[$dispatcher]);
    }
}
