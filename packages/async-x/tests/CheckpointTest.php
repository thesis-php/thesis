<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use const Thesis\Time\ZERO;

#[Test]
final class CheckpointTest
{
    public function checkpointRunsReadyWorkFromMain(): void
    {
        $ran = false;
        task(static function () use (&$ran) {
            delay(ZERO);
            $ran = true;
        });
        for ($i = 0; $i < 10 && !$ran; ++$i) {
            checkpoint();
        }

        Assert::true($ran);
    }

    public function cancellationDuringCheckpointIsDeferredOnlyInsideShield(): void
    {
        $events = [];
        $worker = task(static function () use (&$events) {
            try {
                checkpoint();
            } catch (Cancelled) {
                $events[] = 'cancelled';
            }

            shield(checkpoint(...));
            $events[] = 'yielded';

            try {
                checkpoint();
            } catch (Cancelled) {
                $events[] = 'still cancelled';
            }
        });
        task($worker->cancel(...));

        try {
            $worker->await();
        } catch (TaskCancelled) {
        }

        Assert::same($events, ['cancelled', 'yielded', 'still cancelled']);
    }
}
