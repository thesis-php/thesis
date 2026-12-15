<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;

#[Test]
final class QueueTest
{
    public function workQueuedFromACallbackRunsInTheNextBatch(): void
    {
        $events = [];
        queue(static function () use (&$events) {
            $events[] = 'first';
            queue(static function () use (&$events) {
                $events[] = 'nested';
            });
        });
        queue(static function () use (&$events) {
            $events[] = 'second';
        });
        Assert::same($events, []);
        checkpoint();
        Assert::same($events, ['first', 'second']);
        checkpoint();
        Assert::same($events, ['first', 'second', 'nested']);
    }

    public function cancellingOneRegistrationLeavesTheOtherAlone(): void
    {
        $calls = 0;
        $callback = static function () use (&$calls) {
            ++$calls;
        };
        $cancel = queue($callback);
        $other = queue($callback);
        $cancel();
        $cancel();
        checkpoint();
        $other();
        Assert::same($calls, 1);
    }

    public function aCallbackCanOutliveTheGroupThatQueuedIt(): void
    {
        /** @var Deferred<null> */
        $done = new Deferred();
        async(static function () use ($done) {
            queue(static fn() => $done->complete(null));
        });
        Assert::false($done->isDone);
        checkpoint();
        Assert::true($done->isDone);
    }

    public function cancellingReleasesTheCallbackBeforeTheLoopRuns(): void
    {
        $callback = new class {
            public function __invoke(): never
            {
                Assert::fail('Ran after cancellation.');
            }
        };
        $reference = \WeakReference::create($callback);
        $cancel = queue($callback);
        unset($callback);
        Assert::notNull($reference->get());
        $cancel();
        Assert::null($reference->get());
        checkpoint();
    }

    public function theCancellationClosureReleasesEvenAThrowingCallback(): void
    {
        $failure = new \DomainException();
        $callback = static fn() => throw $failure;
        $reference = \WeakReference::create($callback);
        $cancel = queue($callback);
        unset($callback);
        Assert::same(thrown(checkpoint(...)), $failure);
        Assert::null($reference->get());
        $cancel();
    }
}
