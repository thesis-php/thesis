<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\Time\ZERO;

#[Test]
final class CheckpointTest
{
    public function checkpointResumesInTheNextReadyBatch(): void
    {
        $fiber = new \Fiber(checkpoint(...));
        $fiber->start();
        $fiber->resume();
        Assert::true($fiber->isSuspended());

        checkpoint();
        Assert::true($fiber->isTerminated());
    }

    public function deadlineAtTheEndOfTheBatchCancelsTheCheckpoint(): void
    {
        $worker = task(static function () {
            checkpoint();
            Assert::fail('Continued past the deadline.');
        });

        Expect::exception(TaskCancelled::class);
        $disarm = LOOP->watchTimer(ZERO, $worker->cancel(...));

        try {
            $worker->await();
        } finally {
            $disarm();
        }
    }

    public function awaitingReadyWorkFromMainAlsoPollsStreams(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));

        $writes = 0;
        $cancel = LOOP->watchStream($pair[0], [Event::Write], static function () use (&$writes) {
            ++$writes;
        });

        try {
            task(static fn() => null)->await();
            $beforeCancel = $writes;

            $cancel();
            task(static fn() => null)->await();
            Assert::same([$beforeCancel, $writes], [1, 1]);
        } finally {
            $cancel();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function consecutiveAwaitsFromMainLetBackgroundTimersRun(): void
    {
        $elapsed = false;
        $background = task(static function () use (&$elapsed) {
            delay(ZERO);
            $elapsed = true;
        });
        for ($i = 0; $i < 10 && !$elapsed; ++$i) {
            task(static fn() => null)->await();
        }

        $elapsedDuringAwaits = $elapsed;
        $background->await();
        Assert::true($elapsedDuringAwaits);
    }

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
