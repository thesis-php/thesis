<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Event\CancelCause;
use Thesis\Async\Event\Outcome;
use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Async\Event\TaskCancellationRequested;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Event\TaskResumed;
use Thesis\Async\Event\TaskStarted;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Dispatcher;
use Thesis\Testo\RandomizeSchedule;
use Thesis\Testo\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\observe;
use function Thesis\Async\timeoutOr;
use function Thesis\Async\Trace\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class CancellationTrackerTest
{
    public function followsDeadlineThroughTheTaskTree(): void
    {
        $reports = [];
        $listener = static function (CancelOrigin $report) use (&$reports) {
            $reports[$report->scope] = [$report->cause, $report->by, $report->reason];
        };
        $program = static function (Group $group) {
            $group->task(static fn() => delay(sec(5)), label: 'child');
        };
        $line = __LINE__ + 1;
        $run = static fn() => timeoutOr(sec(1), $program, label: 'request');
        observe(new Dispatcher([new CancellationTracker(), $listener]), $run);

        $reason = "the deadline of task 'request' (timeout 1s) at " . __FILE__ . ':' . $line;
        Assert::same($reports, [
            2 => [CancelCause::Deadline, null, $reason],
            1 => [CancelCause::Deadline, null, $reason],
        ]);
    }

    public function reportsExplicitCancellationAndDaemonShutdown(): void
    {
        $causes = [];
        $listener = static function (CancelOrigin $report) use (&$causes) {
            $causes[$report->scope] = $report->cause;
        };
        observe(new Dispatcher([new CancellationTracker(), $listener]), static fn() => async(
            static function (Group $group) {
                $task = $group->task(static fn() => null);
                $task->cancel();
                Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
                $group->daemon(static fn() => delay(sec(1)));
            },
        ));

        ksort($causes);
        Assert::same($causes, [2 => CancelCause::Handle, 3 => CancelCause::DaemonsAfterTasks]);
    }

    public function describesCancellationsWhenObservationStartsLate(): void
    {
        $reports = [];
        $listener = static function (CancelOrigin $report) use (&$reports) {
            $reports[] = (string) $report;
        };
        $dispatcher = new Dispatcher([new CancellationTracker(), $listener]);

        // The tracker missed the first request and the creation of all these tasks.
        $dispatcher->dispatch(new TaskEnded(taskId: 1, at: sec(1), outcome: Outcome::Cancelled, error: null));
        $causes = [
            2 => CancelCause::Parent,
            3 => CancelCause::ChildFailure,
            4 => CancelCause::CancelChildren,
            5 => CancelCause::DaemonsAfterTasks,
        ];

        foreach ($causes as $id => $cause) {
            $dispatcher->dispatch(new TaskCancellationRequested(taskId: $id, at: sec(2), cause: $cause, by: 9));
            $dispatcher->dispatch(new TaskEnded(taskId: $id, at: sec(3), outcome: Outcome::Cancelled, error: null));
        }

        Assert::same($reports, [
            '#2 #2 is cancelled by the cancellation of #9',
            '#3 #3 is cancelled by the failure of #9',
            '#4 #4 is cancelled by Group::cancelChildren() in #9',
            '#5 #5 is cancelled by the end of the tasks of #9',
        ]);
    }

    public function onlyInheritedCancellationKeepsTheOriginalRequest(): void
    {
        $reports = [];
        $listener = static function (CancelOrigin $report) use (&$reports) {
            $reports[$report->scope] = [$report->at, $report->reason];
        };
        $dispatcher = new Dispatcher([new CancellationTracker(), $listener]);

        $dispatcher->dispatch(new TaskCreated(
            taskId: 1,
            at: sec(0),
            parent: null,
            isDaemon: false,
            label: 'worker',
            limit: null,
            location: null,
        ));
        $dispatcher->dispatch(new TaskCancellationRequested(
            taskId: 1,
            at: sec(1),
            cause: CancelCause::Handle,
            by: null,
        ));
        $dispatcher->dispatch(new TaskCancellationRequested(taskId: 2, at: sec(2), cause: CancelCause::Parent, by: 1));
        $dispatcher->dispatch(new TaskCancellationRequested(taskId: 3, at: sec(3), cause: CancelCause::Handle, by: 1));
        $dispatcher->dispatch(new TaskEnded(taskId: 2, at: sec(4), outcome: Outcome::Cancelled, error: null));
        $dispatcher->dispatch(new TaskEnded(taskId: 3, at: sec(5), outcome: Outcome::Cancelled, error: null));

        Assert::equals($reports, [
            2 => [sec(1), 'Task::cancel() in the main program'],
            3 => [sec(3), "Task::cancel() in task 'worker'"],
        ]);
    }

    public function cleanupFailureTakesPrecedenceOverCancellation(): void
    {
        $dispatcher = new Dispatcher([
            new CancellationTracker(),
            static fn(CancelOrigin $report) => Assert::fail('A failed task reported a cancelled outcome.'),
        ]);
        $failure = new \RuntimeException('cleanup failed');
        $body = static function () use ($failure) {
            try {
                delay(sec(5));
            } finally {
                throw $failure;
            }
        };

        Assert::same(thrown(static fn() => observe($dispatcher, static fn() => timeoutOr(sec(1), $body))), $failure);
    }

    public function listensToNoWaitsAndRuns(): void
    {
        $dispatcher = new Dispatcher([new CancellationTracker()]);

        foreach ([TaskStarted::class, TaskSuspended::class, TaskResumed::class, TaskBodyEnded::class] as $class) {
            Assert::false($dispatcher->listens($class));
        }
    }
}
