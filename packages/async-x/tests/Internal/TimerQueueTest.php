<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop\TimerQueue;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class TimerQueueTest
{
    public function theTimerQueueCannotBeCopied(): void
    {
        Assert::false(new \ReflectionClass(TimerQueue::class)->isCloneable());
    }

    public function runningATimerReleasesItsCallbackWhileTheCancelHandleIsHeld(): void
    {
        $timers = new TimerQueue();
        $target = new \ArrayIterator([]);
        $reference = \WeakReference::create($target);
        $cancelTimer = $timers->add(ZERO, $target->rewind(...));
        unset($target);

        $timers->runDue(ZERO);
        Assert::same($reference->get(), null);
        $cancelTimer();
        Assert::same($timers->nextDeadline(), null);
    }

    public function releasingACallbackCanCancelTheNextDueTimer(): void
    {
        $timers = new TimerQueue();
        $cancelTimer = $timers->add(sec(10), static fn() => Assert::fail('Cancelled timer ran.'));

        $timers->add(ZERO, new readonly class ($cancelTimer) {
            /**
             * @param \Closure(): void $cancelTimer
             */
            public function __construct(
                private \Closure $cancelTimer,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                ($this->cancelTimer)();
            }
        }->__invoke(...));

        $timers->runDue(sec(20));
        Assert::same($timers->nextDeadline(), null);
    }

    public function cancellingTheEarliestTimerLeavesTheNextOneDueFirst(): void
    {
        $timers = new TimerQueue();
        $events = [];
        $cancelLaterTimer = $timers->add(sec(60), static function () use (&$events) {
            $events[] = 'later';
        });
        $timers->add(sec(20), static function () use (&$events) {
            $events[] = 'next';
        });

        $cancelTimer = $timers->add(ZERO, static fn() => Assert::fail('Cancelled timer ran.'));
        $cancelTimer();
        $cancelTimer();
        $timers->runDue(sec(30));
        Assert::same($events, ['next']);
        Assert::equals($timers->nextDeadline(), sec(60));

        $cancelLaterTimer();
        Assert::same($timers->nextDeadline(), null);
    }

    public function expiryReclaimsCancelledTimersEvenWhenACallbackThrows(): void
    {
        $timers = new TimerQueue();
        $noop = static fn() => null;

        for ($i = 0; $i < 1000; ++$i) {
            $timers->add(ZERO, $noop);
        }

        $error = new \DomainException();
        $timers->add(sec(10), static fn() => throw $error);
        $timers->add(sec(30), $noop);

        for ($i = 0; $i < 1000; ++$i) {
            $timers->add(sec(60), $noop)();
        }

        try {
            $timers->runDue(sec(20));
            Assert::fail('Expected the timer callback to throw.');
        } catch (\DomainException $caught) {
            Assert::same($caught, $error);
        }

        $queue = new \ReflectionProperty(TimerQueue::class, 'queue')->getValue($timers);
        \assert($queue instanceof \SplPriorityQueue);
        Assert::true($queue->count() < 100);
    }

    public function cancelledTimersBehindALiveDeadlineAreReclaimed(): void
    {
        $timers = new TimerQueue();
        $events = [];
        $timers->add(sec(10), static function () use (&$events) {
            $events[] = 'first';
        });
        $timers->add(sec(30), static function () use (&$events) {
            $events[] = 'last';
        });

        for ($i = 0; $i < 1000; ++$i) {
            $timers->add(sec(20), static fn() => Assert::fail('Cancelled timer ran.'))();
        }

        $heap = new \ReflectionProperty(TimerQueue::class, 'queue')->getValue($timers);
        \assert($heap instanceof \SplPriorityQueue);
        Assert::true($heap->count() < 100);
        $timers->runDue(sec(60));

        Assert::same($events, ['first', 'last']);
        Assert::same($timers->nextDeadline(), null);
    }
}
