<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;

#[Test]
final class SuspensionTest
{
    public function oldCallbackCannotResumeTheNextWait(): void
    {
        /** @var \SplQueue<Suspension> $waiters */
        $waiters = new \SplQueue();
        $fiber = new \Fiber(static function () use ($waiters) {
            for ($i = 0; $i < 2; ++$i) {
                $waiter = Suspension::forCurrentFiber() ?? throw new \LogicException();
                $waiters->enqueue($waiter);
                $waiter->suspend();
            }
        });

        $fiber->start();
        $first = $waiters->dequeue();
        $first->resume();
        $first->resume();
        Assert::true($fiber->isSuspended());

        $waiters->dequeue()->resume();
        Assert::true($fiber->isTerminated());
    }
}
