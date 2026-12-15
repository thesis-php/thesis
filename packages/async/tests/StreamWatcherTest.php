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
                    Assert::true($watcher->awaitReadable());
                    Assert::same(fread($stream, 1), 'x');
                    Assert::true($watcher->awaitReadable());
                    Assert::same(fread($stream, 1), 'y');
                    Assert::true($watcher->awaitWritable());
                    Assert::true($watcher->awaitReadable());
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
            $read = new \Fiber($watcher->awaitReadable(...));
            $read->start();
            $firstId = new \ReflectionProperty(StreamWatcher::class, 'firstId');
            Assert::true(\is_string($firstId->getValue($watcher)));
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $read->throw($error)), $error);
            Assert::same($firstId->getValue($watcher), null);
            Assert::true($streams->isEmpty);

            $other = new \Fiber($watcher->awaitReadable(...));
            $other->start();
            $read = new \Fiber($watcher->awaitReadable(...));
            $read->start();
            $registrations = new \ReflectionProperty(StreamWatcher::class, 'registrations');
            Assert::true($registrations->getValue($watcher) !== []);
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $read->throw($error)), $error);
            Assert::same($registrations->getValue($watcher), []);
            Assert::false($streams->isEmpty);
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $other->throw($error)), $error);
            Assert::true($streams->isEmpty);

            $watcher->close();
            $watcher = new StreamWatcher($stream);
            $read = new \Fiber($watcher->awaitReadable(...));
            $read->start();
            $other = new \Fiber($watcher->awaitReadable(...));
            $other->start();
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
            $first = new \Fiber($watcher->awaitReadable(...));
            $first->start();
            $wait = static function (int $position) use ($watcher, &$order): void {
                Assert::false($watcher->awaitReadable());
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

    public function peerShutdownWakesHangUpWaits(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);

        try {
            $waiter = new \Fiber($watcher->awaitReadHangUp(...));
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

    public function closingASignalledWriterKeepsTheNextOwnersWait(): void
    {
        $pair = socketPair();
        $first = new StreamWatcher($pair[0]);
        $second = new StreamWatcher($pair[0]);
        $loop = LOOP;

        try {
            $firstWait = new \Fiber($first->awaitWritable(...));
            $secondWait = new \Fiber($second->awaitWritable(...));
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
                    $watcher->awaitWritable();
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
            Assert::true(new StreamWatcher($pair[0])->awaitWritable());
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
                    Assert::true($watcher->awaitWritable());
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
            Assert::true($first->awaitWritable());
            stream_socket_shutdown($pair[1], STREAM_SHUT_WR);
            Assert::true($second->awaitReadable());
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
            $closed = new \Fiber($first->awaitReadable(...));
            $reader = new \Fiber($second->awaitReadable(...));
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
            $reader = new \Fiber($watcher->awaitReadable(...));
            $reader->start();
            virtualTime(static function () use ($watcher) {
                $writer = new \Fiber($watcher->awaitWritable(...));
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
                $cancelled = $group->task($watcher->awaitReadable(...));
                $first = $group->task($watcher->awaitReadable(...));
                $second = $group->task($watcher->awaitReadable(...));
                Assert::true($watcher->awaitWritable());
                $cancelled->cancel();

                Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

                checkpoint();
                Assert::false($first->isDone);
                fwrite($pair[1], 'x');
                Assert::true($first->await());
                Assert::true($second->await());
                Assert::same(fread($pair[0], 1), 'x');

                $first = $group->task($watcher->awaitReadable(...));
                $second = $group->task($watcher->awaitReadable(...));
                checkpoint();
                $watcher->close();
                Assert::false($first->await());
                Assert::false($second->await());
            });

            $watcher->close();
            Assert::false($watcher->awaitReadable());
            Assert::false($watcher->awaitWritable());
            Assert::false($watcher->awaitReadHangUp());
        } finally {
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
