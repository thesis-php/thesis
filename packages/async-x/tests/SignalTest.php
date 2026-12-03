<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\AsyncX\Tests\thrown;

#[Test]
final class SignalTest
{
    public function shutdownWaitRestoresTheHandler(): void
    {
        $previous = pcntl_signal_get_handler(SIGTERM);
        queue(static function () {
            posix_kill(posix_getpid(), SIGTERM);
        });
        Assert::same(awaitShutdownSignal(), SIGTERM);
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
        /** @var \ArrayObject<int, int> $object */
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
            delay(\Thesis\Time\ms(1));
            Assert::same($calls, ['first']);

            posix_kill(posix_getpid(), SIGUSR2);
            delay(\Thesis\Time\ms(1));
            Assert::same($calls, ['first', 'new']);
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
