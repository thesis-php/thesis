<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Time\Stopwatch;
use function Thesis\Async\async;
use function Thesis\Async\block;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Time\hours;
use function Thesis\Time\sec;

#[Test]
final class VirtualTimeTest
{
    #[VirtualTime]
    public function attributeRunsTestOnVirtualTime(): void
    {
        $start = now();
        $watch = Stopwatch::start();

        delay(hours(1));
        block(sec(1));

        Assert::equals(now()->sub($start), sec(3601));
        Assert::true($watch->elapsed() < sec(1));
    }

    #[VirtualTime]
    public function readyTasksRunInQueueOrder(): void
    {
        $seen = [];

        async(static function (Group $group) use (&$seen) {
            foreach ([1, 2, 3] as $item) {
                $group->task(static function () use (&$seen, $item) {
                    $seen[] = $item;
                });
            }
        });
        Assert::same($seen, [1, 2, 3]);
    }
}
