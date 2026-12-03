<?php

declare(strict_types=1);

namespace Thesis\AsyncTrace;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Event\CancelCause;
use Thesis\AsyncX\Event\TaskBodyEnded;
use Thesis\AsyncX\Event\TaskResumed;
use Thesis\AsyncX\Event\TaskStarted;
use Thesis\AsyncX\Event\TaskSuspended;
use Thesis\AsyncX\Group;
use Thesis\Dispatcher;
use function Thesis\AsyncTrace\Tests\thrown;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\observe;
use function Thesis\AsyncX\timeoutOr;
use function Thesis\Time\sec;

#[Test]
final class CancellationTrackerTest
{
    public function followsDeadlineThroughTheTaskTree(): void
    {
        $reports = [];
        $listener = static function (CancelOrigin $report) use (&$reports) {
            $reports[$report->scope] = [$report->cause, $report->by, $report->reason];
        };
        $program = static function (Group $group) {
            $group->task(static fn() => delay(sec(5)), name: 'child');
        };
        $line = __LINE__ + 1;
        $run = static fn() => timeoutOr(sec(1), $program, name: 'request');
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
                $group->task(static fn() => null)->cancel();
                $group->daemon(static fn() => delay(sec(1)));
            },
        ));

        ksort($causes);
        Assert::same($causes, [2 => CancelCause::Handle, 3 => CancelCause::DaemonsAfterTasks]);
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
