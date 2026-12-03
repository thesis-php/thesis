<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
final class DeferredTest
{
    public function anInterruptedAwaitReleasesItsWaiterBeforeCompletion(): void
    {
        /** @var Deferred<null> */
        $pending = new Deferred();
        $fiber = new \Fiber($pending->await(...));
        $fiber->start();
        $error = new \DomainException();
        Assert::same(thrown(static fn() => $fiber->throw($error)), $error);
        Assert::same(new \ReflectionProperty(Deferred::class, 'waiters')->getValue($pending), []);
    }

    public function aLiveLoopReleasesAnUnreachableDeferredAndItsWaiter(): void
    {
        /** @var Deferred<null> */
        $deferred = new Deferred();
        $fiber = new \Fiber(static fn(Deferred $pending) => $pending->await());
        $fiber->start($deferred);
        $reference = \WeakReference::create($fiber);

        unset($deferred, $fiber);
        gc_collect_cycles();

        Assert::null($reference->get());
    }

    public function completionWakesEveryRemainingWaiter(): void
    {
        /** @var Deferred<string> */
        $deferred = new Deferred();

        virtualTime(static fn() => async(static function (Group $group) use ($deferred) {
            $cancelled = $group->task($deferred->await(...));
            $first = $group->task($deferred->await(...));
            $second = $group->task($deferred->await(...));
            delay(sec(1));
            $cancelled->cancel();
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

            Assert::false($deferred->isDone);
            $deferred->complete('ready');
            Assert::true($deferred->isDone);
            Assert::instanceOf(thrown(static fn() => $deferred->fail(new \RuntimeException())), \LogicException::class);
            checkpoint();
            Assert::true($first->isDone);
            Assert::true($second->isDone);
            Assert::same($first->await(), 'ready');
            Assert::same($second->await(), 'ready');
            Assert::same($deferred->await(), 'ready');
        }));
    }

    public function failureIsSharedWithPendingAndLateWaiters(): void
    {
        /** @var Deferred<null> */
        $deferred = new Deferred();
        $error = new \RuntimeException();
        Assert::instanceOf(thrown(static fn() => $deferred->fail(new Cancelled())), \ValueError::class);
        $waiter = new \Fiber(static fn() => thrown($deferred->await(...)));
        $waiter->start();
        Assert::true($waiter->isSuspended());
        $deferred->fail($error);
        checkpoint();
        Assert::true($waiter->isTerminated());
        Assert::same($waiter->getReturn(), $error);
        Assert::instanceOf(thrown(static fn() => $deferred->complete(null)), \LogicException::class);
        Assert::same(thrown($deferred->await(...)), $error);
    }
}
