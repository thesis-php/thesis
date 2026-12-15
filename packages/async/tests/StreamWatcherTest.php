<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Async\Tests\pollAndResume;
use function Thesis\Async\Tests\socketPair;
use function Thesis\Async\Tests\thrown;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class StreamWatcherTest
{
    public function aReaderSurvivesCollectionUntilReadinessAndReleasesItsTask(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $reference = async(static function (Group $group) use ($watcher, $peer) {
                // The Group argument and the extra require frame reproduce premature collection on PHP 8.6.
                $task = $group->task(static function (Group $reader) use ($watcher) {
                    Assert::true(require __DIR__ . '/fixtures/readable.inc');
                });
                $reference = \WeakReference::create($task);
                unset($task);
                $group->task(static function () use ($peer, $reference) {
                    gc_collect_cycles();
                    Assert::instanceOf($reference->get(), Task::class);
                    fwrite($peer, 'x');
                });

                return $reference;
            });

            gc_collect_cycles();
            Assert::null($reference->get());
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function aReadCallbackSeesPhpReadAheadByDefault(): void
    {
        [$stream, $peer] = socketPair();
        stream_set_blocking($stream, false);
        $watcher = new StreamWatcher($stream);
        $bytes = '';

        try {
            fwrite($peer, 'xy');
            Assert::same(fread($stream, 1), 'x');
            Assert::same(stream_get_meta_data($stream)['unread_bytes'], 1);
            $watcher->onReadable(static function () use ($stream, &$bytes) {
                $bytes = fread($stream, 1);
            });
            pollAndResume();
            Assert::same($bytes, 'y');
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function unbufferedWaitsSeeRemainingBytesAndEofAcrossChangesOfDirection(): void
    {
        [$stream, $peer] = socketPair();
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);
        $watcher = new StreamWatcher($stream, unbuffered: true);

        try {
            fwrite($peer, 'xy');
            stream_socket_shutdown($peer, STREAM_SHUT_WR);

            virtualTime(static function () use ($watcher, $stream) {
                timeout(\Thesis\Time\sec(1), static function () use ($watcher, $stream) {
                    Assert::true($watcher->readable());
                    Assert::same(fread($stream, 1), 'x');
                    Assert::true($watcher->readable());
                    Assert::same(fread($stream, 1), 'y');
                    Assert::true($watcher->writable());
                    Assert::true($watcher->readable());
                    Assert::same(fread($stream, 1), '');
                    Assert::true(feof($stream));
                });
            });
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function interruptedAndClosedWaitsReleaseEveryPollRegistration(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);
        $streams = new \ReflectionProperty(Internal\Loop::class, 'streams')->getValue(LOOP);
        \assert($streams instanceof Internal\Loop\Streams);

        try {
            $read = new \Fiber($watcher->readable(...));
            $read->start();
            $first = new \ReflectionProperty(StreamWatcher::class, 'first');
            $firstId = new \ReflectionProperty(StreamWatcher::class, 'firstId');
            Assert::instanceOf($first->getValue($watcher), \WeakReference::class);
            Assert::true(\is_string($firstId->getValue($watcher)));
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $read->throw($error)), $error);
            Assert::same($first->getValue($watcher), null);
            Assert::same($firstId->getValue($watcher), null);
            Assert::true($streams->isEmpty);

            $other = new \Fiber($watcher->readable(...));
            $other->start();
            $read = new \Fiber($watcher->readable(...));
            $read->start();
            $registrations = new \ReflectionProperty(StreamWatcher::class, 'registrations')->getValue($watcher);
            \assert($registrations instanceof \WeakMap);

            foreach ($registrations as $suspension => $_) {
                $error = new \DomainException();
                Assert::same(thrown(static fn() => $read->throw($error)), $error);
                Assert::false(isset($registrations[$suspension]));
            }
            Assert::false($streams->isEmpty);
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $other->throw($error)), $error);
            Assert::true($streams->isEmpty);

            $watcher->close();
            $watcher = new StreamWatcher($stream);
            $read = new \Fiber($watcher->readable(...));
            $read->start();
            $other = new \Fiber($watcher->readable(...));
            $other->start();
            $watcher->onReadable(static fn() => Assert::fail('Watcher was closed.'));
            $watcher->close();
            Assert::true($streams->isEmpty);
            checkpoint();
            Assert::false($read->getReturn());
            Assert::false($other->getReturn());
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function closePreservesWaitOrderAfterTheFirstReaderLeaves(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);
        $order = [];

        try {
            $first = new \Fiber($watcher->readable(...));
            $first->start();
            $wait = static function (int $position) use ($watcher, &$order): void {
                Assert::false($watcher->readable());
                $order[] = $position;
            };
            $second = new \Fiber($wait);
            $second->start(2);
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $first->throw($error)), $error);
            $third = new \Fiber($wait);
            $third->start(3);

            $watcher->close();
            checkpoint();
            Assert::same($order, [2, 3]);
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function anInterruptedRetryDisarmsItsTimer(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $retry = new \Fiber(static fn() => $watcher->delay(\Thesis\Time\sec(60)));
            $retry->start();
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $retry->throw($error)), $error);
            $timers = new \ReflectionProperty(Internal\Loop::class, 'timers')->getValue(LOOP);
            \assert($timers instanceof Internal\Loop\Timers);
            Assert::false($timers->hasReferenced);
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function closingWakesAllRetryDelaysAndDisarmsTheirTimers(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            virtualTime(static function () use ($watcher) {
                $start = now();
                $wait = static fn() => $watcher->delay(\Thesis\Time\sec(10));
                $first = new \Fiber($wait);
                $second = new \Fiber($wait);
                $first->start();
                $second->start();
                $watcher->close();
                checkpoint();
                Assert::false($first->getReturn());
                Assert::false($second->getReturn());
                Assert::equals(now(), $start);
            });
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function duplicateAndClosedReadSubscriptionsFail(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);
        $subscribe = static fn() => $watcher->onReadable(static fn() => null);

        try {
            $subscribe();
            Assert::instanceOf(thrown($subscribe), \LogicException::class);
            $watcher->close();
            Assert::instanceOf(thrown($subscribe), \LogicException::class);
            Assert::false($watcher->readHangUp());
            $ticks = LOOP->tickId;
            Assert::false($watcher->delay(ZERO_DURATION));
            Assert::same(LOOP->tickId, $ticks);
        } finally {
            $watcher->close();
            fclose($reader);
            fclose($writer);
        }
    }

    public function peerShutdownWakesHangUpWaits(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);

        try {
            $waiter = new \Fiber($watcher->readHangUp(...));
            $waiter->start();
            checkpoint();
            Assert::true($waiter->isSuspended());
            stream_socket_shutdown($writer, STREAM_SHUT_WR);
            pollAndResume();
            Assert::true($waiter->isTerminated());
            Assert::true($waiter->getReturn());
        } finally {
            $watcher->close();
            fclose($reader);
            fclose($writer);
        }
    }

    public function readCallbackSurvivesLeavingVirtualTime(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);
        $called = false;

        try {
            virtualTime(static function () use ($watcher, &$called) {
                $watcher->onReadable(static function () use (&$called) {
                    $called = true;
                });
            });
            fwrite($writer, 'x');
            pollAndResume();
            Assert::true($called);
        } finally {
            $watcher->close();
            fclose($reader);
            fclose($writer);
        }
    }

    public function closingTheWatcherInterruptsARetryDelay(): void
    {
        $stream = fopen('php://memory', 'r+');
        \assert($stream !== false);
        $watcher = new StreamWatcher($stream);
        $wait = new \Fiber(static fn() => $watcher->delay(\Thesis\Time\sec(60)));
        $wait->start();
        $watcher->close();
        checkpoint();

        Assert::false($wait->getReturn());
        fclose($stream);
    }

    public function aQueuedProbeRunsWithoutReadinessUnlessClosed(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);
        $calls = 0;
        $probe = static function () use (&$calls) {
            ++$calls;
        };

        try {
            $watcher->onReadable($probe, probe: true);
            Assert::same($calls, 0);
            checkpoint();
            Assert::same($calls, 1);
            $watcher->onReadable($probe, probe: true);
            $watcher->close();
            checkpoint();
            Assert::same($calls, 1);
        } finally {
            $watcher->close();
            fclose($reader);
            fclose($writer);
        }
    }

    public function readCallbackRunsOnceAndCanRearmItself(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);
        $calls = 0;
        $watcher->onReadable(static function () use ($watcher, &$calls) {
            ++$calls;
            $watcher->onReadable(static function () use (&$calls) {
                ++$calls;
            });
        });
        fwrite($writer, 'x');

        for ($i = 0; $i < 5; ++$i) {
            checkpoint();
        }

        Assert::same($calls, 2);
        $watcher->close();
        fclose($reader);
        fclose($writer);
    }

    public function closingOneOwnerKeepsTheOtherOwnersHangUpCallback(): void
    {
        [$reader, $writer] = socketPair();
        $first = new StreamWatcher($reader);
        $second = new StreamWatcher($reader);

        try {
            $calls = 0;
            $first->onReadable(static fn() => Assert::fail('Called after close.'));
            $second->onReadable(static function () use (&$calls) {
                ++$calls;
            }, hangUpOnly: true);

            $first->close();
            stream_socket_shutdown($writer, STREAM_SHUT_WR);
            pollAndResume();
            Assert::same($calls, 1);
        } finally {
            $second->close();
            fclose($reader);
            fclose($writer);
        }
    }

    public function closeSuppressesAnAlreadyQueuedReadCallback(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);
        $watcher->onReadable(static fn() => Assert::fail('Called after close.'));
        fwrite($writer, 'x');
        checkpoint();
        $watcher->close();
        checkpoint();

        Assert::same(fread($reader, 1), 'x');
        fclose($reader);
        fclose($writer);
    }

    public function closingASignalledWriterKeepsTheNextOwnersWait(): void
    {
        $pair = socketPair();
        $first = new StreamWatcher($pair[0]);
        $second = new StreamWatcher($pair[0]);
        $loop = LOOP;

        try {
            $firstWait = new \Fiber($first->writable(...));
            $secondWait = new \Fiber($second->writable(...));
            $firstWait->start();

            // Timers run after polling, before the signalled writer resumes.
            $loop->scheduleAfter(ZERO_DURATION, static function () use ($secondWait, $first) {
                $secondWait->start();
                $first->close();
            });

            $loop->tick();
            $loop->tick();
            Assert::false($firstWait->getReturn());
            $loop->tick();
            Assert::true($secondWait->getReturn());
        } finally {
            $first->close();
            $second->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function cancellationAfterReadinessWinsBeforeTheTaskResumes(): void
    {
        $pair = socketPair();
        $watcher = new StreamWatcher($pair[0]);

        try {
            async(static function (Group $group) use ($watcher) {
                $worker = $group->task(static function () use ($watcher, &$worker) {
                    \assert($worker instanceof Task);
                    LOOP->scheduleAfter(ZERO_DURATION, $worker->cancel(...));
                    $watcher->writable();
                    Assert::fail('Resumed after cancellation.');
                });

                Expect::exception(TaskCancelled::class);
                $worker->await();
            });
        } finally {
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function aCompletedWaitFromMainReleasesTheStreamBeforeAnotherTick(): void
    {
        $pair = socketPair();
        stream_set_blocking($pair[1], false);

        try {
            Assert::true(new StreamWatcher($pair[0])->writable());
            unset($pair[0]);
            Assert::same(fread($pair[1], 1), '');
            Assert::true(feof($pair[1]));
        } finally {
            fclose($pair[1]);
        }
    }

    public function aNewSocketCanBeWatchedBeforeTheNextPollAfterClose(): void
    {
        async(static function () {
            for ($i = 0; $i < 3; ++$i) {
                $pair = socketPair();
                $watcher = new StreamWatcher($pair[0]);

                try {
                    Assert::true($watcher->writable());
                } finally {
                    $watcher->close();
                    fclose($pair[0]);
                    fclose($pair[1]);
                }
            }
        });
    }

    public function completedWaitReleasesTheSocketForItsNextOwner(): void
    {
        $pair = socketPair();
        $first = new StreamWatcher($pair[0]);
        $second = new StreamWatcher($pair[0]);

        try {
            Assert::true($first->writable());
            stream_socket_shutdown($pair[1], STREAM_SHUT_WR);
            Assert::true($second->readable());
            Assert::same(fread($pair[0], 1), '');
        } finally {
            $first->close();
            $second->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function closingOneOwnerKeepsAnotherOwnersReadRegistered(): void
    {
        $pair = socketPair();
        $first = new StreamWatcher($pair[0]);
        $second = new StreamWatcher($pair[0]);

        try {
            $closed = new \Fiber($first->readable(...));
            $reader = new \Fiber($second->readable(...));
            $closed->start();
            $reader->start();
            $first->close();
            checkpoint();
            Assert::true($closed->isTerminated());
            Assert::false($closed->getReturn());
            Assert::true($reader->isSuspended());

            fwrite($pair[1], 'x');
            pollAndResume();
            Assert::true($reader->isTerminated());
            Assert::true($reader->getReturn());
        } finally {
            $first->close();
            $second->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function realStreamWaitSurvivesVirtualRun(): void
    {
        $pair = socketPair();
        $watcher = new StreamWatcher($pair[0]);

        try {
            $reader = new \Fiber($watcher->readable(...));
            $reader->start();
            virtualTime(static function () use ($watcher) {
                $writer = new \Fiber($watcher->writable(...));
                $writer->start();
                pollAndResume();
                Assert::true($writer->isTerminated());
                Assert::true($writer->getReturn());
            });
            Assert::true($reader->isSuspended());
            fwrite($pair[1], 'x');
            pollAndResume();
            Assert::true($reader->isTerminated());
            Assert::true($reader->getReturn());
        } finally {
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function independentWaitsShareOneSocket(): void
    {
        $pair = socketPair();
        $watcher = new StreamWatcher($pair[0]);

        try {
            async(static function (Group $group) use ($watcher, $pair) {
                $cancelled = $group->task($watcher->readable(...));
                $first = $group->task($watcher->readable(...));
                $second = $group->task($watcher->readable(...));
                Assert::true($watcher->writable());
                $cancelled->cancel();

                Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

                checkpoint();
                Assert::false($first->isDone);
                fwrite($pair[1], 'x');
                Assert::true($first->await());
                Assert::true($second->await());
                Assert::same(fread($pair[0], 1), 'x');

                $first = $group->task($watcher->readable(...));
                $second = $group->task($watcher->readable(...));
                checkpoint();
                $watcher->close();
                Assert::false($first->await());
                Assert::false($second->await());
            });

            $watcher->close();
            Assert::false($watcher->readable());
            Assert::false($watcher->writable());
        } finally {
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
