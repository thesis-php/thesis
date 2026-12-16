<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Tests\socketPair;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class CheckpointTest
{
    public function topLevelWaitsPropagateTheQueuedCallbackFailure(): void
    {
        $failure = new \DomainException();
        queue(static fn() => throw $failure);
        Assert::same(Tests\thrown(checkpoint(...)), $failure);

        queue(static fn() => throw $failure);
        Assert::same(Tests\thrown(static fn() => delay(ZERO_DURATION)), $failure);
    }

    public function aThrowingTimerStillFlushesTheStreamWokenByThatTick(): void
    {
        [$stream, $peer] = socketPair();
        $streams = new \ReflectionProperty(Internal\Loop::class, 'streams')->getValue(LOOP);
        \assert($streams instanceof Internal\Loop\Streams);
        $failure = new \DomainException();

        try {
            LOOP->watchStream($stream, Event::Write, static fn() => null);
            onTimer(ZERO_DURATION, static fn() => throw $failure);
            Assert::same(Tests\thrown(LOOP->tick(...)), $failure);
            Assert::true($streams->isEmpty);
            checkpoint();
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function aReadyStreamCannotKeepAnUnrelatedWaitAliveAfterItsCallbackRuns(): void
    {
        [$stream, $peer] = socketPair();

        try {
            $streams = new \ReflectionProperty(Internal\Loop::class, 'streams')->getValue(LOOP);
            \assert($streams instanceof Internal\Loop\Streams);
            $released = false;
            LOOP->watchStream($stream, Event::Write, static function () use ($streams, &$released) {
                LOOP->queue(static function () use ($streams, &$released) {
                    $released = $streams->isEmpty;
                    Assert::true($released);
                });
            });
            Assert::instanceOf(Tests\thrown(static fn() => new Deferred()->await()), Deadlock::class);
            Assert::true($released);
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function checkpointResumesInTheNextReadyBatch(): void
    {
        async(static function () {
            $tick = LOOP->tickId;
            checkpoint();
            Assert::same(LOOP->tickId, str_increment($tick));
        });
    }

    public function deadlineAtTheEndOfTheBatchCancelsTheCheckpoint(): void
    {
        async(static function (Group $scope) {
            $worker = $scope->task(static function () {
                checkpoint();
                Assert::fail('Continued past the deadline.');
            });

            Expect::exception(TaskCancelled::class);
            $loop = LOOP;
            $timerId = $loop->scheduleAfter(ZERO_DURATION, $worker->cancel(...));

            try {
                $worker->await();
            } finally {
                $loop->cancel($timerId);
            }
        });
    }

    public function awaitingReadyWorkFromMainAlsoPollsStreams(): void
    {
        $pair = socketPair();

        $loop = LOOP;
        $suspension = new Suspension();
        $streamId = $loop->watchStream($pair[0], Event::Write, $suspension);

        $reference = \WeakReference::create($suspension);

        try {
            async(static fn() => null);
            $fiber = new \Fiber($suspension->suspend(...));
            $fiber->start();
            Assert::true($fiber->isTerminated());
            unset($fiber, $suspension);
            Assert::same($reference->get(), null);
        } finally {
            $loop->cancel($streamId);
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function consecutiveAsyncCallsFromMainLetBackgroundTimersRun(): void
    {
        $elapsed = false;
        $background = new \Fiber(static function () use (&$elapsed) {
            delay(ZERO_DURATION);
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
        LOOP->queue(static function () use (&$ran) {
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
