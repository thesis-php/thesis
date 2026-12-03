<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Async\Tests\socketPair;
use function Thesis\Async\Tests\thrown;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class StreamWatcherTest
{
    public function readCallbackSurvivesLeavingVirtualTime(): void
    {
        [$reader, $writer] = socketPair();
        $watcher = new StreamWatcher($reader);
        /** @var Deferred<null> */
        $done = new Deferred();

        try {
            virtualTime(static fn() => $watcher->onReadable(static function () use ($done) {
                $done->complete(null);
            }));
            fwrite($writer, 'x');
            $done->await();
            Assert::true($done->isDone);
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
            checkpoint();
            checkpoint();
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
            async(static function (Group $group) use ($first, $second, $pair) {
                $closed = $group->task($first->readable(...));
                $reader = $group->task($second->readable(...));
                checkpoint();
                $first->close();
                Assert::false($closed->await());
                fwrite($pair[1], 'x');
                Assert::true($reader->await());
            });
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
            async(static function (Group $group) use ($watcher, $pair) {
                $reader = $group->task($watcher->readable(...));
                checkpoint();
                Assert::true(virtualTime($watcher->writable(...)));
                fwrite($pair[1], 'x');
                Assert::true($reader->await());
            });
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
