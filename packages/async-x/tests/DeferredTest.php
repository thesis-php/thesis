<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
final class DeferredTest
{
    public function completionReleasesAWaiterFromAnEndedLoop(): void
    {
        /** @var Deferred<null> */
        $deferred = new Deferred();

        $reference = virtualTime(static function () use ($deferred) {
            $fiber = new \Fiber($deferred->await(...));
            $fiber->start();
            $reference = \WeakReference::create($fiber);
            unset($fiber);
            gc_collect_cycles();
            Assert::notNull($reference->get());

            return $reference;
        });

        $deferred->complete(null);
        gc_collect_cycles();
        Assert::null($reference->get());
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
            Assert::true($deferred->complete('ready'));
            Assert::true($deferred->isDone);
            Assert::false($deferred->fail(new \RuntimeException()));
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
        defer(static function () use ($deferred, $error) {
            Assert::true($deferred->fail($error));
        });

        Assert::same(thrown($deferred->await(...)), $error);
        Assert::false($deferred->complete(null));
        Assert::same(thrown($deferred->await(...)), $error);
    }
}
