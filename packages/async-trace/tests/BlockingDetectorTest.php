<?php

declare(strict_types=1);

namespace Thesis\AsyncTrace;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Event\TaskCancellationRequested;
use Thesis\AsyncX\Event\TaskStarted;
use Thesis\AsyncX\Event\TaskSuspended;
use Thesis\AsyncX\Group;
use Thesis\Dispatcher;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\block;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\now;
use function Thesis\AsyncX\observe;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toNs;

#[Test]
final class BlockingDetectorTest
{
    public function reportsRunLongerThanThresholdBetweenItsWaits(): void
    {
        $line = __LINE__ + 2;
        $reports = self::reports(static fn() => async(static function (Group $group) {
            $group->task(static function () {
                delay(sec(1));
                block(ms(120));
                delay(sec(1));
            }, name: 'work');
        }));

        Assert::same($reports, [
            '#2 ' . self::at("task 'work'", $line) . ' has run 0.12s without a wait: from Thesis\AsyncX\delay() at '
            . self::file($line + 1) . ' to Thesis\AsyncX\delay() at ' . self::file($line + 3),
        ]);
    }

    public function reportsNothingForRunsUpToThreshold(): void
    {
        $reports = self::reports(static fn() => async(static function (Group $group) {
            $group->task(static function () {
                block(ms(50));
                delay(sec(1));
                block(ms(50));
            });
        }));

        Assert::same($reports, []);
    }

    public function reportsRunFromStartToEndOfTask(): void
    {
        $line = __LINE__ + 2;
        $reports = self::reports(static fn() => async(static function (Group $group) {
            $group->task(static fn() => block(sec(2)));
        }));

        Assert::same($reports, [
            '#2 ' . self::at('task', $line) . ' has run 2s without a wait: from the start of the task'
            . ' to the end of the task body',
        ]);
    }

    public function endsRunOfBodyAtJoin(): void
    {
        $line = __LINE__ + 2;
        $reports = self::reports(static fn() => async(static function (Group $group) {
            $group->task(static fn() => delay(sec(1)));
            delay(sec(1));
            block(ms(100));
        }));

        Assert::same($reports, [
            '#1 ' . self::at('task', $line - 1) . ' has run 0.1s without a wait: from Thesis\AsyncX\delay() at '
            . self::file($line + 1) . ' to the end of the task body',
        ]);
    }

    public function namesScopeItHasNotSeenByItsId(): void
    {
        /** @var list<string> $reports */
        $reports = [];
        $listener = static function (BlockingRun $report) use (&$reports) {
            $reports[] = (string) $report;
        };
        $dispatcher = new Dispatcher([new BlockingDetector(threshold: ms(50)), $listener]);

        $dispatcher->dispatch(new TaskStarted(id: 9, at: now()));
        block(ms(100));
        $dispatcher->dispatch(new TaskSuspended(id: 9, at: now(), caller: null, target: null));

        Assert::same($reports, ['#9 #9 has run 0.1s without a wait: from the start of the task to a wait of unknown code']);
    }

    public function givesStructuredReport(): void
    {
        /** @var list<BlockingRun> $reports */
        $reports = [];
        $listener = static function (BlockingRun $report) use (&$reports) {
            $reports[] = $report;
        };
        $start = now();
        $dispatcher = new Dispatcher([new BlockingDetector(threshold: ms(100)), $listener]);
        observe($dispatcher, static fn() => async(static function (Group $group) {
            $group->task(static function () {
                delay(sec(1));
                block(ms(250));
            });
        }));

        $report = $reports[0] ?? null;
        Assert::instanceOf($report, BlockingRun::class);
        Assert::same($report->scope, 2);
        Assert::same(toNs($report->at->sub($start)), 1_000_000_000);
        Assert::same(toNs($report->duration), 250_000_000);
    }

    public function listensToNoCancellations(): void
    {
        $dispatcher = new Dispatcher([new BlockingDetector(threshold: ms(100))]);

        Assert::false($dispatcher->listens(TaskCancellationRequested::class));
    }

    private static function at(string $what, int $line): string
    {
        return $what . ' at ' . self::file($line);
    }

    private static function file(int $line): string
    {
        return __FILE__ . ':' . $line;
    }

    /**
     * @param callable(): mixed $program
     * @return list<string>
     */
    private static function reports(callable $program): array
    {
        /** @var list<string> $reports */
        $reports = [];
        $listener = static function (BlockingRun $report) use (&$reports) {
            $reports[] = (string) $report;
        };
        observe(new Dispatcher([new BlockingDetector(threshold: ms(50)), $listener]), $program);

        return $reports;
    }
}
