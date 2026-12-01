<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX;

use Testo\Assert;
use Testo\Test;
use Thesis\Time\Stopwatch;
use function Thesis\AsyncX\burnCpu;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\now;
use function Thesis\Time\hours;
use function Thesis\Time\sec;

/**
 * The suite has no VirtualTimePlugin: a test runs on virtual time only by the attribute.
 */
#[Test]
final class VirtualTimeTest
{
    #[VirtualTime]
    public function attributeRunsTestOnVirtualTime(): void
    {
        $start = now();
        $watch = Stopwatch::start();

        delay(hours(1));
        burnCpu(sec(1));

        Assert::equals(now()->sub($start), sec(3601));
        Assert::true($watch->elapsed() < sec(1));
    }
}
