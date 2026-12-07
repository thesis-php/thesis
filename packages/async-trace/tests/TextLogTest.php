<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Event\TaskEvent;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Dispatcher;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\observe;
use function Thesis\Async\timeoutOr;
use function Thesis\Async\Trace\Tests\unheardEvents;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class TextLogTest
{
    public function writesLifecycleOfNamedTimeout(): void
    {
        $log = self::record(static fn() => timeoutOr(ms(125), static fn() => delay(sec(1)), name: 'fetch user'));

        Assert::same($log->lines, [
            "0 #1 task 'fetch user' (timeout 0.125s) in root",
            '0 #1 started',
            '0 #1 suspended in Thesis\Async\delay',
            '0.125 #1 cancel requested: Deadline',
            '0.125 #1 resumed',
            '0.125 #1 body ended',
            '0.125 #1 cancelled',
        ]);
    }

    public function writesWaitWithUnknownCaller(): void
    {
        $log = new TextLog();

        new Dispatcher([$log])->dispatch(new TaskSuspended(taskId: 1, at: now(), caller: null, target: null));

        Assert::same($log->lines, ['0 #1 suspended']);
    }

    public function takesNoEventOfNewerAsyncItDoesNotKnow(): void
    {
        Assert::false(new Dispatcher([new TextLog()])->listens(TaskEvent::class));
    }

    public function listensToEveryEventOfAsync(): void
    {
        Assert::same(unheardEvents(new TextLog()), []);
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
