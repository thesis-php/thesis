<?php

declare(strict_types=1);

namespace Thesis\Http\Body\Internal;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Body\Chunks;
use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Io\Buffer;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use Thesis\Io\StringReader;
use const Thesis\Http\EMPTY_BODY;

#[Test]
final class IncomingBodyTest
{
    public function takingTheReaderReleasesItFromTheMessage(): void
    {
        $source = new Chunks(['abc']);
        $ref = \WeakReference::create($source);
        $body = self::body($source);
        Assert::false($body->isClaimed);
        Assert::same($body->takeReader(), $source);
        Assert::true($body->isClaimed);
        $body->close();
        Assert::same($source->read(3), 'abc');
        unset($source);
        Assert::null($ref->get());
        Expect::exception(\LogicException::class);
        $body->takeReader();
    }

    public function closingDiscardsAnUnclaimedBody(): void
    {
        $source = new Chunks(['abc']);
        $body = self::body($source);
        $body->close();
        Assert::true($body->isClaimed);
        $body->close();
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function droppingAnUnclaimedBodyClosesTheReader(): void
    {
        $source = new Chunks(['abc']);
        $body = self::body($source);
        unset($body);
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function collectionKeepsTheFinalTrailers(): void
    {
        $fields = new Headers(['x-end' => 'yes']);
        $source = new Chunks(static function () use ($fields) {
            yield 'abc';

            return $fields;
        });
        $body = self::body($source);
        Assert::same($body->readBytes(3), 'abc');
        Assert::same($body->trailers(), $fields);
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function jsonUsesTheRequestedOptions(): void
    {
        $body = self::body(new InMemory('{"n":123456789012345678901}'));
        $value = $body->readJson(false, 2, JSON_BIGINT_AS_STRING, 40);
        Assert::instanceOf($value, \stdClass::class);
        Assert::same($value->n, '123456789012345678901');
    }

    public function bufferedCollectionRespectsTheLimit(): void
    {
        $buffer = new Buffer(bytes: "3\r\nabc\r\n0\r\n\r\n");
        $body = self::body(new ChunkedReader($buffer, new StringReader('')));
        Expect::exception(\OverflowException::class);
        $body->readBytes(2);
    }

    public function collectsBufferedChunks(): void
    {
        $buffer = new Buffer(bytes: "3\r\nabc\r\n0\r\n\r\nnext");
        $body = self::body(new ChunkedReader($buffer, new StringReader('')));
        Assert::same($body->readBytes(3), 'abc');
        Assert::same($buffer->drain(), 'next');
    }

    public function drainingKeepsTheFinalFieldsAndClosesTheReader(): void
    {
        $fields = new Headers(['x-end' => 'yes']);
        $source = new Chunks(static function () use ($fields) {
            yield 'abc';

            return $fields;
        });
        $body = self::body($source);
        $body->drain();
        Assert::same($body->trailers(), $fields);
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    #[DataSet([true])]
    #[DataSet([false])]
    public function aReadFailureClosesTheSourceAndKeepsTheClaim(bool $drain): void
    {
        $source = new class implements BodyReader {
            public ?int $size = null;

            public bool $isBuffered = false;

            public bool $mayHaveTrailers = false;

            public bool $isClosed = false;

            public function read(int $max): never
            {
                Assert::same($max, 8192);

                throw new ReadFailed('The body failed.');
            }

            public function trailers(): Headers
            {
                throw new \LogicException('No trailers on failure.');
            }

            public function close(): void
            {
                $this->isClosed = true;
            }
        };
        $body = self::body($source);
        Expect::exception(ReadFailed::class);

        try {
            if ($drain) {
                $body->drain();
            } else {
                $body->readBytes(8192);
            }
        } finally {
            Assert::true($source->isClosed);
            Assert::true($body->isClaimed);
        }
    }

    public function trailersAloneLeaveAnEmptyBodyAvailable(): void
    {
        $body = self::body(EMPTY_BODY);
        Assert::true($body->trailers()->isEmpty);
        $body->drain();
        Assert::true($body->trailers()->isEmpty);
        Expect::exception(\LogicException::class);
        $body->readBytes(0);
    }

    public function chunksClaimImmediatelyAndKeepTheFinalFields(): void
    {
        $fields = new Headers(['x-end' => 'yes']);
        $source = new Chunks(static function () use ($fields) {
            yield 'abc';

            return $fields;
        });
        $body = self::body($source);
        $chunks = $body->getIterator(2);
        Assert::true($body->isClaimed);
        $body->close();
        Assert::same(iterator_to_array($chunks), ['ab', 'c']);
        Assert::same($body->trailers(), $fields);
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function droppingAnUnstartedIteratorClosesTheSource(): void
    {
        $source = new Chunks(['abc']);
        $body = self::body($source);
        $chunks = $body->getIterator(1);
        unset($chunks);
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function leavingTheLoopEarlyClosesTheSource(): void
    {
        $source = new Chunks(['abc']);
        $body = self::body($source);

        foreach ($body->getIterator(1) as $byte) {
            Assert::same($byte, 'a');
            break;
        }

        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function afterTransferTheReaderOwnsTheTrailers(): void
    {
        $body = self::body(EMPTY_BODY);
        $reader = $body->takeReader();
        Assert::true($reader->trailers()->isEmpty);
        Expect::exception(\LogicException::class);
        $body->trailers();
    }

    private static function body(BodyReader $reader): IncomingBody
    {
        return new class ($reader) extends IncomingBody {};
    }
}
