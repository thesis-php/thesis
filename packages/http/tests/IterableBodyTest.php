<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Body\IterableBody;
use Thesis\Io\StreamClosed;

#[Test]
final class IterableBodyTest
{
    public static function readsOnlyAsFarAsRequested(): void
    {
        $advanced = false;
        $body = new IterableBody(static function () use (&$advanced) {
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
        $body = new IterableBody(static function () {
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
        $body = new IterableBody(static function () {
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
            $body = new IterableBody($chunks);
            Assert::true($body->mayHaveTrailers);
            Assert::same($body->read(1), 'a');
            Assert::same($body->discard(), $trailers);
            $body->close();
            Assert::same($body->trailers(), $trailers);
        }
    }

    public static function keepsGeneratorTrailersPendingUntilEof(): void
    {
        $body = new IterableBody(static function () {
            yield 'last';
        });
        Assert::same($body->read(4), 'last');

        Expect::exception(\LogicException::class);
        $body->trailers();
    }

    public static function collectsAnIterable(): void
    {
        $body = new IterableBody(['one', '', 'two']);
        Assert::false($body->mayHaveTrailers);
        Assert::same($body->trailers(), EMPTY_HEADERS);
        Assert::same($body->readAll(), 'onetwo');
    }
}
