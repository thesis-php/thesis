<?php

declare(strict_types=1);

namespace Thesis\AsyncTrace;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Event\TaskEvent;
use Thesis\AsyncX\Event\TaskSuspended;
use Thesis\Dispatcher;
use function Thesis\AsyncTrace\Tests\unheardEvents;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\now;
use function Thesis\AsyncX\observe;
use function Thesis\AsyncX\timeoutOr;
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
            '0 #1 suspended in Thesis\AsyncX\delay',
            '0.125 #1 cancel requested: Deadline',
            '0.125 #1 resumed',
            '0.125 #1 body ended',
            '0.125 #1 cancelled',
        ]);
    }

    public function writesWaitWithUnknownCaller(): void
    {
        $log = new TextLog();

        new Dispatcher([$log])->dispatch(new TaskSuspended(id: 1, at: now(), caller: null, target: null));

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
