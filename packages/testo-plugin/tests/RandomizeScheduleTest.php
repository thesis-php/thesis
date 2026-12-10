<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin;

use Testo\Expect;
use Testo\Test;
use function Thesis\Async\randomizeSchedule;

#[Test]
#[RandomizeSchedule]
final class RandomizeScheduleTest
{
    public function randomizesOnRealTime(): void
    {
        Expect::exception(\LogicException::class)->withMessage('A randomized schedule is already active.');

        randomizeSchedule(static fn() => null, seed: 1);
    }

    #[VirtualTime, RandomizeSchedule]
    public function repeatedAttributeAppliesOnceOnVirtualTime(): void
    {
        Expect::exception(\LogicException::class)->withMessage('A randomized schedule is already active.');

        randomizeSchedule(static fn() => null, seed: 1);
    }
}
