<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX;

use Testo\Assert;
use Testo\Test;
use Thesis\Time\Stopwatch;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\now;
use function Thesis\Time\ms;

/**
 * The suite has no EventLoopPlugin: a test runs in the event loop only by the attribute.
 */
#[Test]
final class EventLoopTest
{
    #[EventLoop]
    public function attributeRunsTestInEventLoopOnRealTime(): void
    {
        $start = now();
        $watch = Stopwatch::start();

        delay(ms(10));

        Assert::true(now()->sub($start) >= ms(10));
        Assert::true($watch->elapsed() >= ms(10));
    }
}
