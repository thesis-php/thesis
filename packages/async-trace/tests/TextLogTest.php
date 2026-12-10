<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Dispatcher;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\observe;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class TextLogTest
{
    public function writesLifecycleOfNamedTimeout(): void
    {
        $line = __LINE__ + 1;
        $log = self::record(static fn() => timeoutOr(ms(125), static fn() => delay(sec(1)), label: 'fetch user'));

        Assert::same($log->lines, [
            "0 #1 task 'fetch user' (timeout 0.125s) in root",
            '0 #1 started',
            '0 #1 suspended in Thesis\Async\delay() at ' . __FILE__ . ':' . $line,
            '0.125 #1 cancel requested: Deadline',
            '0.125 #1 resumed',
            '0.125 #1 body ended',
            '0.125 #1 cancelled',
        ]);
    }

    public function writesTheOriginalClassOfADecodedFailure(): void
    {
        $log = new TextLog();
        $event = TaskEventCodec::decode(<<<'JSON'
            {"event":"TaskEnded","taskId":4,"at":"19","outcome":"Failed","error":{"class":"App\\RemoteFailure","message":"closed","file":"/app/run.php","line":32}}
            JSON);
        new Dispatcher([$log])->dispatch($event);

        Assert::same($log->lines, ['0 #4 failed with RemoteFailure']);
    }

    public function writesWaitWithUnknownCaller(): void
    {
        $log = new TextLog();

        new Dispatcher([$log])->dispatch(new TaskSuspended(taskId: 1, at: now(), callSite: null, target: null));

        Assert::same($log->lines, ['0 #1 suspended']);
    }

    /**
     * @param callable(): mixed $program
     */
    private static function record(callable $program): TextLog
    {
        $log = new TextLog();
        observe(new Dispatcher([$log]), $program);

        return $log;
    }
}
