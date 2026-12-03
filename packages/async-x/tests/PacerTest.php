<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;

#[Test]
final class PacerTest
{
    public function tryPaceGetsAFreshBudgetAfterAnIndependentWait(): void
    {
        $pacer = new Pacer(perTick: 1);
        Assert::true($pacer->tryPace());
        Assert::false($pacer->tryPace());
        checkpoint();
        Assert::true($pacer->tryPace());
    }

    public function aCopyHasItsOwnBudget(): void
    {
        $pacer = new Pacer(perTick: 1);
        Assert::true($pacer->tryPace());
        Assert::true((clone $pacer)->tryPace());
        Assert::false($pacer->tryPace());
    }

    public function switchingClocksPreservesTheCurrentTickBudget(): void
    {
        $pacer = new Pacer(perTick: 1);
        Assert::true(virtualTime($pacer->tryPace(...)));
        Assert::false(virtualTime($pacer->tryPace(...)));
        checkpoint();
        Assert::true($pacer->tryPace());
    }

    public function resumedCallerKeepsOtherCallersOperationsInTheSameTick(): void
    {
        $pacer = new Pacer(perTick: 2);
        $pacer->pace();
        $pacer->pace();
        $other = new \Fiber(static function () use ($pacer) {
            checkpoint();
            $pacer->pace();
        });
        $other->start();
        $pacer->pace();

        Assert::true($other->isTerminated());
        Assert::false($pacer->tryPace());
    }

    public function yieldsBeforeTheFirstOperationOfEachNewBatch(): void
    {
        $completed = 0;
        $worker = new \Fiber(static function () use (&$completed) {
            $pacer = new Pacer(perTick: 2);

            for ($i = 0; $i < 5; ++$i) {
                $pacer->pace();
                ++$completed;
            }
        });

        $worker->start();
        Assert::same($completed, 2);
        checkpoint();
        Assert::same($completed, 4);
        checkpoint();
        Assert::same($completed, 5);
        Assert::true($worker->isTerminated());
    }
}
