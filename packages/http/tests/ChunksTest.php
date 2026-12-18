<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use function Thesis\Async\async;
use function Thesis\Async\throwIfCancelled;

#[Test]
final class ChunksTest
{
    public static function releasesTheGeneratorAndPreservesItsFailureAsTheCause(): void
    {
        $error = new \RuntimeException('Chunk failed.');
        $produce = static function () use ($error) {
            yield 'x';

            throw $error;
        };
        $chunks = $produce();
        $reference = \WeakReference::create($chunks);
        $body = new Chunks($chunks);
        unset($chunks);

        Assert::same($body->read(1), 'x');
        Expect::exception(ReadFailed::class)->withPrevious($error);

        try {
            $body->read(1);
        } finally {
            Assert::null($reference->get());
        }
    }

    public static function preservesCancellationObservedByTheGenerator(): void
    {
        async(static function (Group $group) {
            $produce = static function () use ($group) {
                $group->cancelChildren();
                throwIfCancelled();

                yield 'x';
            };
            $chunks = $produce();
            $reference = \WeakReference::create($chunks);
            $body = new Chunks($chunks);
            unset($chunks);
            $reading = $group->task(static fn() => $body->read(1));

            Expect::exception(TaskCancelled::class);

            try {
                $reading->await();
            } finally {
                Assert::null($reference->get());
            }
        });
    }

    public static function readsOnlyAsFarAsRequested(): void
    {
        $advanced = false;
        $body = new Chunks(static function () use (&$advanced) {
            yield '';
            yield 'first';
            $advanced = true;
            yield 'second';
        });

        Assert::same($body->read(2), 'fi');
        Assert::same($body->read(100), 'rst');
        Assert::same($advanced, false);
        Assert::same($body->read(100), 'second');
        Assert::same($advanced, true);
        Assert::same($body->read(1), null);
        Assert::same($body->read(1), null);
        Assert::same($body->trailers(), EMPTY_HEADERS);
    }

    public static function closingWhileTheGeneratorWaitsFailsThePendingRead(): void
    {
        $body = new Chunks(static function () {
            \Fiber::suspend();

            yield 'x';
        });
        $reading = new \Fiber(static fn() => $body->read(1));
        $reading->start();
        Assert::true($reading->isSuspended());

        new \Fiber($body->close(...))->start();

        Expect::exception(StreamClosed::class);
        $reading->resume();
    }

    public static function closingBeforeReadingSkipsIteration(): void
    {
        $body = new Chunks(static function () {
            yield throw new \LogicException('Unexpected iteration.');
        });
        $body->close();

        Expect::exception(StreamClosed::class);
        $body->read(1);
    }

    public static function exposesGeneratorTrailersAfterTheLastRead(): void
    {
        $trailers = new Headers(['X-Count' => '1']);
        $produce = static function () use ($trailers) {
            yield 'abc';

            return $trailers;
        };

        foreach ([$produce(), $produce] as $chunks) {
            $body = new Chunks($chunks);
            Assert::true($body->mayHaveTrailers);
            Assert::same($body->read(1), 'a');
            Assert::same($body->read(8), 'bc');
            Assert::null($body->read(8));
            $body->close();
            Assert::same($body->trailers(), $trailers);
        }
    }

    public static function keepsGeneratorTrailersPendingUntilEof(): void
    {
        $body = new Chunks(static function () {
            yield 'last';
        });
        Assert::same($body->read(4), 'last');

        Expect::exception(\LogicException::class);
        $body->trailers();
    }

    public static function collectsAnIterable(): void
    {
        $body = new Chunks(['one', '', 'two']);
        Assert::false($body->mayHaveTrailers);
        Assert::same($body->trailers(), EMPTY_HEADERS);
        Assert::same($body->read(3), 'one');
        Assert::same($body->read(3), 'two');
        Assert::same($body->read(3), null);
    }
}
