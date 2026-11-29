<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop\Clock;
use function Thesis\Time\sec;

#[Test]
final class ClockTest
{
    public function theQueueAndItsCancellationHandleCannotBeCopied(): void
    {
        $clock = new Clock();
        $timer = $clock->add(sec(10), static fn() => null);
        Assert::false(new \ReflectionClass($timer)->isCloneable());
        Assert::false(new \ReflectionClass($clock)->isCloneable());
        $timer->cancel();
    }

    public function cancelledTimersBehindALiveDeadlineAreReclaimed(): void
    {
        $clock = new Clock();
        $events = [];
        $clock->add(sec(10), static function () use (&$events) {
            $events[] = 'first';
        });
        $clock->add(sec(30), static function () use (&$events) {
            $events[] = 'last';
        });

        $cancelled = new \WeakMap();
        for ($i = 0; $i < 1000; ++$i) {
            $timer = $clock->add(sec(20), static fn() => Assert::fail('Cancelled timer fired.'));
            $cancelled[$timer] = true;
            $timer->cancel();
            $timer->cancel();
        }
        unset($timer);

        Assert::true(\count($cancelled) < 100);
        $later = Clock::now()->add(sec(60));
        $first = $clock->expired($later) ?? throw new \LogicException('Missing first timer.');
        $first();
        $last = $clock->expired($later) ?? throw new \LogicException('Missing last timer.');
        $last();
        Assert::same($events, ['first', 'last']);
        Assert::same($clock->tillNext(), null);
    }
}
