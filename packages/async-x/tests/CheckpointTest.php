<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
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
        async(static function (Group $scope) {
            $worker = $scope->task(static function () {
                checkpoint();
                Assert::fail('Continued past the deadline.');
            });

            Expect::exception(TaskCancelled::class);
            $cancelTimer = Loop::get()->watchTimer(ZERO, $worker->cancel(...));

            try {
                $worker->await();
            } finally {
                $cancelTimer();
            }
        });
    }

    public function awaitingReadyWorkFromMainAlsoPollsStreams(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));

        $loop = Loop::get();
        $suspension = new Suspension();
        $loop->watchStream($pair[0], Event::Write, $suspension);

        $reference = \WeakReference::create($suspension);

        try {
            async(static fn() => null);
            $fiber = new \Fiber($suspension->suspend(...));
            $fiber->start();
            Assert::true($fiber->isTerminated());
            unset($fiber, $suspension);
            Assert::same($reference->get(), null);
        } finally {
            if (($pending = $reference->get()) !== null) {
                $loop->unwatchStream($pair[0], $pending);
            }
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function consecutiveAsyncCallsFromMainLetBackgroundTimersRun(): void
    {
        $elapsed = false;
        $background = new \Fiber(static function () use (&$elapsed) {
            delay(ZERO);
            $elapsed = true;
        });
        $background->start();

        for ($i = 0; $i < 10 && !$elapsed; ++$i) {
            async(static fn() => null);
        }

        Assert::true($elapsed);
        Assert::true($background->isTerminated());
    }

    public function checkpointRunsReadyWorkFromMain(): void
    {
        $ran = false;
        Loop::get()->queue(static function () use (&$ran) {
            $ran = true;
        });
        checkpoint();

        Assert::true($ran);
    }

    public function cancellationDuringCheckpointIsDeferredOnlyInsideShield(): void
    {
        async(static function (Group $scope) {
            $events = [];
            $worker = $scope->task(static function () use (&$events) {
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
            $scope->task($worker->cancel(...));

            try {
                $worker->await();
            } catch (TaskCancelled) {
            }

            Assert::same($events, ['cancelled', 'yielded', 'still cancelled']);
        });
    }
}
