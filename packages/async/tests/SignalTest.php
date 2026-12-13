<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\pollAndResume;
use function Thesis\Async\Tests\thrown;

#[Test]
final class SignalTest
{
    public function aHandlerMayUnsubscribeTheNextHandlerForTheSameSignal(): void
    {
        $calls = [];
        $first = onSignal(SIGUSR1, static function () use (&$calls, &$second) {
            $calls[] = 'first';
            /** @var \Closure $second Assigned before the signal is sent. */
            $second();
        });
        $second = onSignal(SIGUSR1, static function () use (&$calls) {
            $calls[] = 'second';
        });

        $third = onSignal(SIGUSR1, static function () use (&$calls) {
            $calls[] = 'third';
        });

        try {
            posix_kill(posix_getpid(), SIGUSR1);
            checkpoint();
            Assert::same($calls, ['first', 'third']);
        } finally {
            $first();
            $second();
            $third();
        }
    }

    public function leavingTheTrapWakesPendingReceivers(): void
    {
        $receiver = trapSignals([SIGUSR1, SIGUSR1], static function (SignalTrap $trap) {
            $fiber = new \Fiber(static fn() => thrown($trap->receive(...)));
            $fiber->start();
            Assert::true($fiber->isSuspended());

            return $fiber;
        });

        checkpoint();
        Assert::instanceOf($receiver->getReturn(), \LogicException::class);
    }

    public function aCancelledCallerCannotEnterATrap(): void
    {
        $entered = false;
        Tests\assertGroupCancelled(static function (Group $group) use (&$entered) {
            $group->task(static function () use (&$entered) {
                try {
                    checkpoint();
                } finally {
                    trapSignals([SIGUSR1], static function () use (&$entered) {
                        $entered = true;
                    });
                }
            });
            checkpoint();
            $group->cancelChildren();
        });
        Assert::false($entered);
    }

    public function onePollHandlesAStaleSignalByteAndAReadyStreamTogether(): void
    {
        [$reader, $writer] = Tests\socketPair();
        $pending = onSignal(SIGUSR1, static fn() => Assert::fail('Subscription was released.'));
        $keepPipe = onSignal(SIGUSR2, static fn() => null);
        $read = new Internal\Suspension();
        $id = Internal\LOOP->watchStream($reader, Event::Read, $read);
        $poll = new \ReflectionMethod(Internal\Loop::class, 'pollEvents');

        try {
            $signals = new \ReflectionProperty(Internal\Loop::class, 'signals')->getValue(Internal\LOOP);
            \assert($signals instanceof Internal\Loop\Signals);
            $pipe = new \ReflectionProperty(Internal\Loop\Signals::class, 'pipe')->getValue($signals);
            \assert(\is_array($pipe) && \is_resource($pipe[0] ?? null));

            posix_kill(posix_getpid(), SIGUSR1);
            $pending();
            fwrite($writer, 'x');
            Assert::same($poll->invoke(Internal\LOOP, \Thesis\Time\ZERO_DURATION), true);
            Assert::false($read->wake());
            Assert::same(fread($reader, 1), 'x');
            Assert::same(stream_get_contents($pipe[0]), '');
            checkpoint();
            Assert::same($poll->invoke(Internal\LOOP, \Thesis\Time\ZERO_DURATION), false);
        } finally {
            Internal\LOOP->cancel($id);
            $pending();
            $keepPipe();
            fclose($reader);
            fclose($writer);
        }
    }

    public function duplicateNumbersShareOneTrapSubscription(): void
    {
        $signals = new \ReflectionProperty(Internal\Loop::class, 'signals')->getValue(Internal\LOOP);
        \assert($signals instanceof Internal\Loop\Signals);
        $subscriptions = new \ReflectionProperty($signals, 'subscriptions');
        trapSignals([SIGUSR1, SIGUSR1], static function () use ($signals, $subscriptions) {
            $active = $subscriptions->getValue($signals);
            \assert(\is_array($active));
            Assert::count($active, 1);
        });
    }

    public function shutdownWaitRestoresTheHandler(): void
    {
        $previous = pcntl_signal_get_handler(SIGTERM);
        $waiter = new \Fiber(awaitShutdownSignal(...));
        $waiter->start();
        Assert::true($waiter->isSuspended());
        posix_kill(posix_getpid(), SIGTERM);
        pollAndResume();
        Assert::true($waiter->isTerminated());
        Assert::same($waiter->getReturn(), SIGTERM);
        Assert::same(pcntl_signal_get_handler(SIGTERM), $previous);
    }

    public function cancellingAWaitRestoresTheHandler(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        async(static function (Group $group) {
            $task = $group->task(static fn() => awaitSignal(SIGUSR1));
            checkpoint();
            $task->cancel();
            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
        });
        Assert::same(pcntl_signal_get_handler(SIGUSR1), $previous);
    }

    public function trapKeepsOnePendingDeliveryPerNumber(): void
    {
        $trap = trapSignals([SIGUSR1, SIGUSR2], static function (SignalTrap $trap) {
            foreach ([SIGUSR2, SIGUSR1, SIGUSR2] as $signal) {
                posix_kill(posix_getpid(), $signal);
                checkpoint();
            }

            return $trap;
        });

        Assert::same($trap->receive(), SIGUSR2);
        Assert::same($trap->receive(), SIGUSR1);
        Assert::instanceOf(thrown($trap->receive(...)), \LogicException::class);
    }

    public function aThrowingDestructorCannotInterruptSignalRestoration(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $async = pcntl_async_signals(false);
        $error = new \DomainException();

        try {
            $release = onSignal(SIGUSR1, self::throwOnRelease($error));
            Assert::same(thrown($release), $error);
            $release();
            Assert::same(pcntl_signal_get_handler(SIGUSR1), $previous);
            Assert::false(pcntl_async_signals());
        } finally {
            pcntl_signal(SIGUSR1, $previous);
            pcntl_async_signals($async);
        }
    }

    public function subscriptionSurvivesAVirtualBodyFailureUntilReleased(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $failure = new \DomainException();
        $calls = 0;
        $release = null;
        $run = static function () use (&$release, &$calls, $failure) {
            $release = onSignal(SIGUSR1, static function () use (&$calls) {
                ++$calls;
            });

            throw $failure;
        };

        try {
            Assert::same(thrown(static fn() => virtualTime($run)), $failure);
            posix_kill(posix_getpid(), SIGUSR1);
            checkpoint();
            Assert::same($calls, 1);
        } finally {
            $release?->__invoke();
        }

        Assert::same(pcntl_signal_get_handler(SIGUSR1), $previous);
    }

    public function keepingTheReleaseClosureDoesNotRetainTheHandler(): void
    {
        /** @var \ArrayObject<int, int> */
        $object = new \ArrayObject();
        $handler = $object->offsetUnset(...);
        $reference = \WeakReference::create($object);
        $release = onSignal(SIGUSR1, $handler);
        unset($handler, $object);
        $release();
        Assert::null($reference->get());
        $release();
    }

    public function replacingTheLastSubscriptionDiscardsItsPendingSignal(): void
    {
        virtualTime(static function () {
            $calls = [];
            $old = onSignal(SIGUSR2, static function () use (&$calls) {
                $calls[] = 'old';
            });
            $third = onSignal(SIGWINCH, static function () use (&$calls) {
                $calls[] = 'third';
            });
            $new = null;
            $first = onSignal(SIGUSR1, static function () use ($old, &$calls, &$new) {
                $calls[] = 'first';
                $old();
                $new = onSignal(SIGUSR2, static function () use (&$calls) {
                    $calls[] = 'new';
                });
            });
            posix_kill(posix_getpid(), SIGUSR1);
            posix_kill(posix_getpid(), SIGUSR2);
            posix_kill(posix_getpid(), SIGWINCH);
            checkpoint();
            Assert::same($calls, ['first', 'third']);

            posix_kill(posix_getpid(), SIGUSR2);
            checkpoint();
            Assert::same($calls, ['first', 'third', 'new']);
            $third();
            $first();
            \assert($new !== null);
            $new();
        });
    }

    public function repeatedSubscriptionsShareDeliveryUntilTheLastRelease(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $calls = 0;
        $handler = static function () use (&$calls) {
            ++$calls;
        };

        $first = onSignal(SIGUSR1, $handler);
        $second = onSignal(SIGUSR1, $handler);

        try {
            posix_kill(posix_getpid(), SIGUSR1);
            checkpoint();
            Assert::same($calls, 1);

            $first();
            $first();
            posix_kill(posix_getpid(), SIGUSR1);
            checkpoint();
            Assert::same($calls, 2);
        } finally {
            $first();
            $second();
        }
        Assert::same(pcntl_signal_get_handler(SIGUSR1), $previous);
    }

    /**
     * @return \Closure(): void
     */
    private static function throwOnRelease(\Throwable $error): \Closure
    {
        return new readonly class ($error) {
            public function __construct(
                private \Throwable $error,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                throw $this->error;
            }
        }->__invoke(...);
    }
}
