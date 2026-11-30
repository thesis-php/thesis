<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop\Clock;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class ClockTest
{
    public function theTimerQueueCannotBeCopied(): void
    {
        Assert::false(new \ReflectionClass(Clock::class)->isCloneable());
    }

    public function firingReleasesTheCallbackWhileTheDisarmHandleIsHeld(): void
    {
        $clock = Clock::real();
        $target = new \ArrayIterator([]);
        $reference = \WeakReference::create($target);
        $disarm = $clock->arm(ZERO, $target->rewind(...));
        unset($target);

        $clock->fireExpired();
        Assert::same($reference->get(), null);
        $disarm();
        Assert::same($clock->tillNext(), null);
    }

    public function releasingACallbackCanCancelTheNextDueTimer(): void
    {
        $clock = Clock::virtual();
        $disarm = $clock->arm(sec(10), static fn() => Assert::fail('Cancelled timer fired.'));

        $clock->arm(ZERO, new readonly class ($disarm) {
            /**
             * @param \Closure(): void $disarm
             */
            public function __construct(
                private \Closure $disarm,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                ($this->disarm)();
            }
        }->__invoke(...));

        $clock->advance(sec(20));
        $clock->fireExpired();
        Assert::same($clock->tillNext(), null);
    }

    public function cancellingTheEarliestTimerLeavesTheNextOneDueFirst(): void
    {
        $clock = Clock::virtual();
        $events = [];
        $disarmLater = $clock->arm(sec(60), static function () use (&$events) {
            $events[] = 'later';
        });
        $clock->arm(sec(20), static function () use (&$events) {
            $events[] = 'next';
        });

        $disarm = $clock->arm(ZERO, static fn() => Assert::fail('Cancelled timer fired.'));
        $disarm();
        $disarm();
        $clock->advance(sec(30));
        $clock->fireExpired();
        Assert::same($events, ['next']);
        Assert::true($clock->tillNext() !== null);

        $disarmLater();
        Assert::same($clock->tillNext(), null);
    }

    public function expiryReclaimsCancelledTimersEvenWhenACallbackThrows(): void
    {
        $clock = Clock::virtual();
        $noop = static fn() => null;

        for ($i = 0; $i < 1000; ++$i) {
            $clock->arm(ZERO, $noop);
        }

        $error = new \DomainException();
        $clock->arm(sec(10), static fn() => throw $error);
        $clock->arm(sec(30), $noop);

        for ($i = 0; $i < 1000; ++$i) {
            $clock->arm(sec(60), $noop)();
        }

        try {
            $clock->advance(sec(20));
            $clock->fireExpired();
            Assert::fail('Expected the timer callback to throw.');
        } catch (\DomainException $caught) {
            Assert::same($caught, $error);
        }

        $queue = new \ReflectionProperty(Clock::class, 'queue')->getValue($clock);
        \assert($queue instanceof \SplPriorityQueue);
        Assert::true($queue->count() < 100);
    }

    public function cancelledTimersBehindALiveDeadlineAreReclaimed(): void
    {
        $clock = Clock::virtual();
        $events = [];
        $clock->arm(sec(10), static function () use (&$events) {
            $events[] = 'first';
        });
        $clock->arm(sec(30), static function () use (&$events) {
            $events[] = 'last';
        });

        for ($i = 0; $i < 1000; ++$i) {
            $clock->arm(sec(20), static fn() => Assert::fail('Cancelled timer fired.'))();
        }

        $heap = new \ReflectionProperty(Clock::class, 'queue')->getValue($clock);
        \assert($heap instanceof \SplPriorityQueue);
        Assert::true($heap->count() < 100);
        $clock->advance(sec(60));
        $clock->fireExpired();

        Assert::same($events, ['first', 'last']);
        Assert::same($clock->tillNext(), null);
    }
}
