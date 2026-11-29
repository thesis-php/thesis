<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Expect;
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

    public function firingReleasesTheCallbackBeforeTheBodyReturns(): void
    {
        $clock = new Clock();
        $target = new \ArrayIterator([]);
        $reference = \WeakReference::create($target);
        $clock->withTimer(
            duration: ZERO,
            onExpiry: $target->rewind(...),
            body: static function () use ($clock, &$target, $reference) {
                $target = null;
                $clock->fireExpired(Clock::now()->add(sec(1)));
                Assert::same($reference->get(), null);
            },
        );
    }

    public function leavingTheBodyWithAnExceptionRemovesItsTimer(): void
    {
        $clock = new Clock();
        Expect::exception(\DomainException::class);

        try {
            $clock->withTimer(
                duration: ZERO,
                onExpiry: static fn() => Assert::fail('Cancelled timer fired.'),
                body: static fn() => throw new \DomainException(),
            );
        } finally {
            $clock->fireExpired(Clock::now()->add(sec(1)));
            Assert::same($clock->pending, 0);
        }
    }

    public function releasingACallbackCanCancelTheNextDueTimer(): void
    {
        $clock = new Clock();
        $next = new \Fiber($clock->withTimer(...));
        $next->start(sec(10), static fn() => Assert::fail('Cancelled timer fired.'), \Fiber::suspend(...));

        $target = new readonly class ($next) {
            /**
             * @param \Fiber<*, *, *, *> $next
             */
            public function __construct(
                private \Fiber $next,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                $this->next->resume();
            }
        };
        $clock->withTimer(ZERO, $target, static function () use ($clock, &$target) {
            $target = null;
            $clock->fireExpired(Clock::now()->add(sec(20)));
        });

        Assert::true($next->isTerminated());
    }

    public function cancellingTheEarliestTimerLeavesTheNextOneDueFirst(): void
    {
        $clock = new Clock();
        $events = [];
        $later = new \Fiber($clock->withTimer(...));
        $later->start(sec(60), static function () use (&$events) {
            $events[] = 'later';
        }, \Fiber::suspend(...));
        $next = new \Fiber($clock->withTimer(...));
        $next->start(sec(20), static function () use (&$events) {
            $events[] = 'next';
        }, \Fiber::suspend(...));

        $clock->withTimer(ZERO, static fn() => Assert::fail('Cancelled timer fired.'), static fn() => null);
        $clock->fireExpired(Clock::now()->add(sec(30)));
        Assert::same($events, ['next']);
        Assert::same($clock->pending, 1);

        $next->resume();
        $later->resume();
        Assert::same($clock->tillNext(), null);
    }

    public function cancelledTimersBehindALiveDeadlineAreReclaimed(): void
    {
        $clock = new Clock();
        $events = [];
        $first = new \Fiber($clock->withTimer(...));
        $last = new \Fiber($clock->withTimer(...));
        $first->start(sec(10), static function () use (&$events) {
            $events[] = 'first';
        }, \Fiber::suspend(...));
        $last->start(sec(30), static function () use (&$events) {
            $events[] = 'last';
        }, \Fiber::suspend(...));

        for ($i = 0; $i < 1000; ++$i) {
            $clock->withTimer(sec(20), static fn() => Assert::fail('Cancelled timer fired.'), static fn() => null);
        }

        $heap = new \ReflectionProperty(Clock::class, 'heap')->getValue($clock);
        \assert($heap instanceof \SplPriorityQueue);
        Assert::true($heap->count() < 100);
        $clock->fireExpired(Clock::now()->add(sec(60)));
        $first->resume();
        $last->resume();

        Assert::same($events, ['first', 'last']);
        Assert::same($clock->pending, 0);
        Assert::same($clock->tillNext(), null);
    }
}
