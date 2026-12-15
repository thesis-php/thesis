<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Backend;
use Io\Poll\Context;
use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\pollAndResume;
use function Thesis\Async\Tests\socketPair;
use function Thesis\Async\Tests\thrown;
use const Thesis\Async\Internal\LOOP;

#[Test]
final class StreamSubscriptionTest
{
    public function hangUpWaitsForShutdownOnEpollAndReadabilityElsewhere(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $calls = 0;
            $watcher->onReadHangUp(static function () use (&$calls) {
                ++$calls;
            });
            pollAndResume();
            Assert::same($calls, 0);
            fwrite($peer, 'x');
            pollAndResume();
            Assert::same($calls, new Context()->getBackend() === Backend::Epoll ? 0 : 1);
            Assert::same(fread($stream, 1), 'x');
            stream_socket_shutdown($peer, STREAM_SHUT_WR);
            pollAndResume();
            Assert::same($calls, 1);
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function duplicateAndClosedReadSubscriptionsFail(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);
        $subscribe = static fn() => $watcher->onReadable(static fn() => Assert::fail('Called after close.'));

        try {
            $subscribe();
            Assert::instanceOf(thrown($subscribe), \LogicException::class);
            $hangUp = static fn() => $watcher->onReadHangUp(static fn() => Assert::fail('Unexpected hangup.'));
            Assert::instanceOf(thrown($hangUp), \LogicException::class);
            $watcher->close();
            Assert::instanceOf(thrown($hangUp), \LogicException::class);
            Assert::instanceOf(thrown($subscribe), \LogicException::class);
            fwrite($peer, 'x');
            pollAndResume();
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function closeSuppressesAnAlreadyQueuedCallback(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $watcher->onReadable(static fn() => Assert::fail('Called after close.'));
            fwrite($peer, 'x');
            checkpoint();
            $watcher->close();
            checkpoint();
            Assert::same(fread($stream, 1), 'x');
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function aReadCallbackSeesPhpReadAheadByDefault(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);
        stream_set_blocking($stream, false);

        try {
            fwrite($peer, 'xy');
            Assert::same(fread($stream, 1), 'x');
            Assert::same(stream_get_meta_data($stream)['unread_bytes'], 1);
            $bytes = '';
            $cancel = $watcher->onReadable(static function () use ($stream, &$bytes) {
                $bytes = fread($stream, 1);
            });
            pollAndResume();
            Assert::same($bytes, 'y');
            $cancel();
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function readCallbackSurvivesLeavingVirtualTime(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $called = false;
            virtualTime(static function () use ($watcher, &$called) {
                $watcher->onReadable(static function () use (&$called) {
                    $called = true;
                });
            });
            fwrite($peer, 'x');
            pollAndResume();
            Assert::true($called);
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function aReadCallbackRunsOnceAndCanRearmItself(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $calls = 0;
            $cancel = $watcher->onReadable(static function () use ($watcher, &$calls) {
                ++$calls;
                $watcher->onReadable(static function () use (&$calls) {
                    ++$calls;
                });
            });
            fwrite($peer, 'x');
            pollAndResume();
            Assert::same($calls, 1);
            $cancel();
            pollAndResume();
            Assert::same($calls, 2);
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function unsubscribingKeepsTheWaitAndAnotherWatchersCallback(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);
        $other = new StreamWatcher($stream, unbuffered: true);

        try {
            $calls = 0;
            $reader = new \Fiber($watcher->awaitReadable(...));
            $reader->start();
            $cancel = $watcher->onReadable(static fn() => Assert::fail('Called after cancellation.'));
            $other->onReadHangUp(static function () use (&$calls) {
                ++$calls;
            });
            $cancel();
            $cancel();
            checkpoint();
            Assert::true($reader->isSuspended());
            stream_socket_shutdown($peer, STREAM_SHUT_WR);
            pollAndResume();
            Assert::true($reader->getReturn());
            Assert::same($calls, 1);
        } finally {
            $other->close();
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function aQueuedCallbackCannotConsumeTheNextSubscription(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $cancel = $watcher->onReadable(static fn() => Assert::fail('Called after cancellation.'));
            fwrite($peer, 'x');
            checkpoint();
            $cancel();
            $calls = 0;
            $watcher->onReadable(static function () use (&$calls) {
                ++$calls;
            });
            $cancel();
            checkpoint();
            Assert::same($calls, 0);
            checkpoint();
            Assert::same($calls, 1);
            Assert::same(fread($stream, 1), 'x');
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function unsubscribeReleasesTheCallbackBeforeTheNextTick(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $callback = new class {
                public function __invoke(): never
                {
                    Assert::fail('Called after cancellation.');
                }
            };
            $reference = \WeakReference::create($callback);
            $cancel = $watcher->onReadable($callback);
            unset($callback);
            $cancel();
            Assert::null($reference->get());
            $streams = new \ReflectionProperty(Internal\Loop::class, 'streams')->getValue(LOOP);
            \assert($streams instanceof Internal\Loop\Streams);
            Assert::true($streams->isEmpty);
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }

    public function keepingTheUnsubscribeClosureDoesNotKeepTheDeliveredCallback(): void
    {
        [$stream, $peer] = socketPair();
        $watcher = new StreamWatcher($stream);

        try {
            $callback = new class {
                public function __invoke(): void {}
            };
            $reference = \WeakReference::create($callback);
            $cancel = $watcher->onReadable($callback);
            unset($callback);
            Assert::notNull($reference->get());
            fwrite($peer, 'x');
            pollAndResume();
            Assert::null($reference->get());
            $cancel();
        } finally {
            $watcher->close();
            fclose($stream);
            fclose($peer);
        }
    }
}
