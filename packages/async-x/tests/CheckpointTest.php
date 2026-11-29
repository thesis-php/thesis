<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\Time\ZERO;

#[Test]
final class CheckpointTest
{
    public function awaitingReadyWorkFromMainAlsoPollsStreams(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));

        $writable = false;
        $watcher = LOOP->watchStream($pair[0], [Event::Write], static function () use (&$writable) {
            $writable = true;
        });

        try {
            task(static fn() => null)->await();
            Assert::true($writable);
        } finally {
            $watcher->cancel();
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
