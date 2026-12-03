<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Internal\Loop\Timers;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class TimersTest
{
    public function onlyWatchdogsCannotKeepTheLoopAlive(): void
    {
        $timers = new Timers();
        $noop = static fn() => null;
        $cancelled = $timers->add(sec(1), $noop, referenced: false);
        $timers->add(sec(2), $noop, referenced: false);
        Assert::false($timers->hasReferenced);
        $timers->add(sec(3), $noop);
        Assert::true($timers->hasReferenced);
        Assert::true($timers->cancel($cancelled));
        Assert::false($timers->cancel($cancelled));
        $timers->runDue(sec(2));
        Assert::true($timers->hasReferenced);
        $timers->runDue(sec(3));
        Assert::false($timers->hasReferenced);
        Assert::false($timers->hasEntries);
    }

    public function cancellingCompactsOnlyWhenDeadEntriesOutnumberLiveTimersEvenIfReleaseThrows(): void
    {
        $timers = new Timers();
        $noop = static fn() => null;
        $heap = new \ReflectionProperty(Timers::class, 'queue');
        $ids = [];

        for ($i = 0; $i < 99; ++$i) {
            $ids[] = $timers->add(sec($i), $noop);
        }

        $error = new \DomainException();
        $last = $timers->add(sec(99), new readonly class ($error) {
            public function __construct(
                private \Throwable $error,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                throw $this->error;
            }
        }->__invoke(...));

        foreach (\array_slice($ids, 0, 50) as $id) {
            $timers->cancel($id);
        }

        $before = $heap->getValue($timers);
        \assert($before instanceof \SplPriorityQueue);
        Assert::same($before->count(), 100);
        Assert::same(thrown(static fn() => $timers->cancel($last)), $error);
        $after = $heap->getValue($timers);
        \assert($after instanceof \SplPriorityQueue);
        Assert::same($after->count(), 49);
    }

    public function aTimerWakesItsSuspensionOnlyAtTheDeadline(): void
    {
        $timers = new Timers();
        $wait = new Suspension();
        $fiber = new \Fiber($wait->suspend(...));
        $fiber->start();
        $timers->add(sec(2), $wait);
        Assert::equals($timers->nextDeadline(), sec(2));
        $timers->runDue(sec(1));
        LOOP->tick();
        Assert::true($fiber->isSuspended());
        $timers->runDue(sec(2));
        LOOP->tick();
        Assert::true($fiber->isTerminated());
        Assert::null($timers->nextDeadline());
    }

    public function dueTimerIsRemovedBeforeCallingItsHandler(): void
    {
        $timers = new Timers();
        $timers->add(ZERO_DURATION, static function () use ($timers) {
            Assert::false($timers->hasEntries);
        });
        $timers->runDue(ZERO_DURATION);
    }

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

        Assert::same(thrown(static fn() => $timers->runDue(sec(20))), $error);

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
