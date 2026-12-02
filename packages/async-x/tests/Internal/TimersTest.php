<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop\Timers;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class TimersTest
{
    public function theTimerQueueCannotBeCopied(): void
    {
        Assert::false(new \ReflectionClass(Timers::class)->isCloneable());
    }

    public function runningATimerReleasesItsCallbackWhileTheCancelHandleIsHeld(): void
    {
        $timers = new Timers();
        $target = new \ArrayIterator([]);
        $reference = \WeakReference::create($target);
        $timerId = $timers->add(ZERO_DURATION, $target->rewind(...));
        unset($target);

        $timers->runDue(ZERO_DURATION);
        Assert::same($reference->get(), null);
        $timers->cancel($timerId);
        Assert::same($timers->nextDeadline(), null);
    }

    public function releasingACallbackCanCancelTheNextDueTimer(): void
    {
        $timers = new Timers();
        $timerId = $timers->add(sec(10), static fn() => Assert::fail('Cancelled timer ran.'));

        $timers->add(ZERO_DURATION, new readonly class ($timers, $timerId) {
            public function __construct(
                private Timers $timers,
                private string $timerId,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                $this->timers->cancel($this->timerId);
            }
        }->__invoke(...));

        $timers->runDue(sec(20));
        Assert::same($timers->nextDeadline(), null);
    }

    public function cancellingTheEarliestTimerLeavesTheNextOneDueFirst(): void
    {
        $timers = new Timers();
        $events = [];
        $laterId = $timers->add(sec(60), static function () use (&$events) {
            $events[] = 'later';
        });
        $timers->add(sec(20), static function () use (&$events) {
            $events[] = 'next';
        });

        $timerId = $timers->add(ZERO_DURATION, static fn() => Assert::fail('Cancelled timer ran.'));
        $timers->cancel($timerId);
        $timers->cancel($timerId);
        $timers->runDue(sec(30));
        Assert::same($events, ['next']);
        Assert::equals($timers->nextDeadline(), sec(60));

        $timers->cancel($laterId);
        Assert::same($timers->nextDeadline(), null);
    }

    public function expiryReclaimsCancelledTimersEvenWhenACallbackThrows(): void
    {
        $timers = new Timers();
        $noop = static fn() => null;

        for ($i = 0; $i < 1000; ++$i) {
            $timers->add(ZERO_DURATION, $noop);
        }

        $error = new \DomainException();
        $timers->add(sec(10), static fn() => throw $error);
        $timers->add(sec(30), $noop);

        for ($i = 0; $i < 1000; ++$i) {
            $timers->cancel($timers->add(sec(60), $noop));
        }

        try {
            $timers->runDue(sec(20));
            Assert::fail('Expected the timer callback to throw.');
        } catch (\DomainException $caught) {
            Assert::same($caught, $error);
        }

        $queue = new \ReflectionProperty(Timers::class, 'queue')->getValue($timers);
        \assert($queue instanceof \SplPriorityQueue);
        Assert::true($queue->count() < 100);
    }

    public function cancelledTimersBehindALiveDeadlineAreReclaimed(): void
    {
        $timers = new Timers();
        $events = [];
        $timers->add(sec(10), static function () use (&$events) {
            $events[] = 'first';
        });
        $timers->add(sec(30), static function () use (&$events) {
            $events[] = 'last';
        });

        for ($i = 0; $i < 1000; ++$i) {
            $timers->cancel($timers->add(sec(20), static fn() => Assert::fail('Cancelled timer ran.')));
        }

        $heap = new \ReflectionProperty(Timers::class, 'queue')->getValue($timers);
        \assert($heap instanceof \SplPriorityQueue);
        Assert::true($heap->count() < 100);
        $timers->runDue(sec(60));

        Assert::same($events, ['first', 'last']);
        Assert::same($timers->nextDeadline(), null);
    }
}
