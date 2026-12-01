<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\InactiveWatcherException;
use Io\Poll\PollException;
use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class InterruptedWaitTest
{
    public function interruptedAsyncJoinsCleanupBeforePropagatingTheError(): void
    {
        $events = [];
        $error = new \DomainException();
        $completionSuspension = new Suspension();
        $caller = new \Fiber(static function () use (&$events, $completionSuspension) {
            try {
                async(static function () use (&$events) {
                    try {
                        delay(sec(60));
                    } finally {
                        shield(checkpoint(...));
                        $events[] = 'cleaned';
                    }
                });
            } catch (\DomainException $caught) {
                $events[] = $caught;
            }

            $completionSuspension->wake();
        });

        $caller->start();
        checkpoint();
        $caller->throw($error);
        $caller->throw(new \DomainException('again'));
        Assert::true($caller->isSuspended());
        $completionSuspension->suspend();
        Assert::true($caller->isTerminated());

        Assert::same($events, ['cleaned', $error]);
    }

    public function signalsInterruptingMainStillJoinCleanup(): void
    {
        $first = new \DomainException('first');
        /** @var \SplQueue<\Throwable> $errors */
        $errors = new \SplQueue();
        $errors->enqueue($first);
        $errors->enqueue(new PollException('second'));
        $errors->enqueue(thrown(new Suspension()->suspend(...)));
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: 0);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));

        try {
            $context = new Context();
            $watcher = $context->add(new \StreamPollHandle($pair[0]), [Event::Read]);
            $watcher->remove();
            $saved = thrown(static fn() => $watcher->modifyEvents([Event::Write]));
            Assert::instanceOf($saved, InactiveWatcherException::class);
            $errors->enqueue($saved);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }

        $cleaned = false;
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $asyncSignals = pcntl_async_signals(true);

        try {
            pcntl_signal(SIGUSR1, static fn() => throw $errors->dequeue());
            $signalMain = static function () {
                posix_kill(posix_getpid(), SIGUSR1);
            };
            $body = static function () use ($signalMain, &$cleaned) {
                Loop::get()->queue($signalMain);

                try {
                    delay(sec(60));
                } finally {
                    Loop::get()->queue($signalMain);
                    Loop::get()->queue($signalMain);
                    Loop::get()->queue($signalMain);
                    shield(checkpoint(...));
                    $cleaned = true;
                }
            };

            $caught = thrown(static fn() => async($body));
            Assert::true($errors->isEmpty());
            Assert::true($cleaned);
            Assert::same($caught, $first);
        } finally {
            pcntl_signal(SIGUSR1, $previous);
            pcntl_async_signals($asyncSignals);
        }
    }

    public function resumingAnIdleWorkerLeavesItAvailableForTheNextTask(): void
    {
        virtualTime(static function () {
            $worker = async(static fn() => \Fiber::getCurrent() ?? throw new \LogicException());
            $payload = new \stdClass();
            $reference = \WeakReference::create($payload);
            $worker->resume($payload);
            unset($payload);
            Assert::null($reference->get());
            $worker->resume();

            Assert::same(async(static fn() => \Fiber::getCurrent()), $worker);

            $error = new \DomainException();
            Assert::same(thrown(static fn() => $worker->throw($error)), $error);

            Assert::same(async(static fn() => 42), 42);
        });
    }

    public function resumingAWorkerAfterVirtualTimeExitsTerminatesIt(): void
    {
        $worker = virtualTime(static fn() => async(static fn() => \Fiber::getCurrent() ?? throw new \LogicException()));
        $worker->resume();
        Assert::true($worker->isTerminated());
    }

    public function interruptedCheckpointCannotResumeTheNextWait(): void
    {
        $fiber = new \Fiber(static function () {
            try {
                checkpoint();
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $fiber->start();
        $fiber->throw(new \DomainException());
        checkpoint();
        Assert::true($fiber->isSuspended());
    }

    public function resumingTheFiberEarlyStillWaitsForTheTaskResult(): void
    {
        async(static function (Group $scope) {
            $target = $scope->task(static fn() => 42);
            $fiber = new \Fiber($target->await(...));
            $fiber->start();
            $fiber->resume();
            $stillWaiting = $fiber->isSuspended();

            $target->await();
            checkpoint();

            Assert::true($stillWaiting);
            Assert::same($fiber->getReturn(), 42);
        });
    }

    public function interruptedTimerCannotWakeTheNextWait(): void
    {
        $fiber = new \Fiber(static function () {
            try {
                delay(ZERO);
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $fiber->start();
        $fiber->throw(new \DomainException());
        delay(ZERO);
        Assert::true($fiber->isSuspended());
    }

    public function completionAlreadyQueuedCannotWakeTheNextWait(): void
    {
        async(static function (Group $scope) {
            $fiber = new \Fiber(static function (Task $task) {
                try {
                    $task->await();
                } catch (\DomainException) {
                    \Fiber::suspend();
                }
            });
            $target = $scope->task(static function () use ($fiber) {
                Loop::get()->queue(static function () use ($fiber) {
                    $fiber->throw(new \DomainException());
                });
            });
            $fiber->start($target);
            delay(ZERO);
            async(static fn() => null);

            Assert::true($fiber->isSuspended());
        });
    }
}
