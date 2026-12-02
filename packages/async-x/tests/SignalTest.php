<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
final class SignalTest
{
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

    public function aThrowingStreamDestructorStillRestoresSignals(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $async = pcntl_async_signals(false);
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $error = new \DomainException();

        try {
            $run = static function () use ($pair, $error) {
                onSignal(SIGUSR1, static function () {});
                Loop::get()->watchStream($pair[0], Event::Read, self::throwOnRelease($error));
            };

            Assert::same(thrown(static fn() => virtualTime($run)), $error);
            Assert::same(pcntl_signal_get_handler(SIGUSR1), $previous);
            Assert::false(pcntl_async_signals());
        } finally {
            pcntl_signal(SIGUSR1, $previous);
            pcntl_async_signals($async);
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function aThrowingSignalDestructorStopsCleanupBeforeTimers(): void
    {
        $error = new \DomainException();
        $reference = null;
        $cancel = null;
        $run = static function () use ($error, &$reference, &$cancel) {
            $timer = new \ArrayIterator([]);
            $reference = \WeakReference::create($timer);
            $loop = Loop::get();
            $id = $loop->watchTimer(sec(10), $timer->rewind(...));
            $cancel = static fn() => $loop->cancel($id);
            onSignal(SIGUSR1, self::throwOnRelease($error));
        };

        Assert::same(thrown(static fn() => virtualTime($run)), $error);
        \assert($reference !== null);
        Assert::instanceOf($reference->get(), \ArrayIterator::class);
        \assert($cancel !== null);
        $cancel();
        Assert::null($reference->get());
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
            onSignal(SIGUSR1, static function () use ($old, &$calls) {
                $calls[] = 'first';
                $old();
                onSignal(SIGUSR2, static function () use (&$calls) {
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
        });
    }

    public function closingTheLoopRejectsSubscriptionsFromDestructors(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR2);
        $async = pcntl_async_signals();

        try {
            virtualTime(static function () {
                $owner = new class {
                    public function handle(): void {}

                    public function __destruct()
                    {
                        try {
                            onSignal(SIGUSR2, static function () {});
                        } catch (\LogicException) {
                        }
                    }
                };
                onSignal(SIGUSR1, $owner->handle(...));
            });
            Assert::same(pcntl_signal_get_handler(SIGUSR2), $previous);
            Assert::same(pcntl_async_signals(), $async);
        } finally {
            pcntl_signal(SIGUSR2, $previous);
            pcntl_async_signals($async);
        }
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
