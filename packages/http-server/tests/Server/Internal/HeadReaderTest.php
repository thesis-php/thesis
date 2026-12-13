<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Stub\TimedReader;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\StringReader;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Http\thrown;
use function Thesis\Net\socketPair;
use function Thesis\Time\sec;

#[Test]
final class HeadReaderTest
{
    public function yieldsBeforeConsumingABufferedKeepAliveRequest(): void
    {
        $wire = "GET /next HTTP/1.1\r\nHost: example.test\r\n\r\n";
        $buffer = new Buffer();
        $buffer->write($wire);
        $reader = new HeadReader($buffer, new StringReader(''), new Config(0), 'http', null);
        $reading = new \Fiber(static fn() => $reader->read(true));

        $reading->start();
        $beforeNextTick = $buffer->count();
        checkpoint();

        Assert::same($beforeNextTick, \strlen($wire));
        Assert::same($buffer->count(), 0);
        Assert::notNull($reading->getReturn());
    }

    public function yieldsOnceForEachKeepAliveHeadFromASocket(): void
    {
        async(static function (Group $group) {
            [$socket, $peer] = socketPair();
            $wire = "GET /next HTTP/1.1\r\nHost: example.test\r\n\r\n";
            $buffer = new Buffer();
            $buffer->write($wire);
            $peer->write($wire);
            $reader = new HeadReader($buffer, $socket, new Config(0), 'http', new SocketDeadlines($group, sec(5)));

            foreach ([$wire, ''] as $buffered) {
                $reading = new \Fiber(static fn() => $reader->read(true));
                $reading->start();
                Assert::same($buffer->count(), \strlen($buffered));
                Assert::true($reading->isSuspended());
                checkpoint();
                Assert::true($reading->isTerminated());
                Assert::notNull($reading->getReturn());
            }
        });
    }

    public function yieldsBeforeStartingASocketReadWithoutADeadlineQueue(): void
    {
        [$socket, $peer] = socketPair();
        $reader = new HeadReader(new Buffer(), $socket, new Config(0), 'http', null);
        $reading = new \Fiber(static fn() => $reader->read(true));
        $reading->start();
        checkpoint();

        try {
            Assert::null($socket->tryRead(1));
        } finally {
            $peer->write("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

            while (!$reading->isTerminated()) {
                checkpoint();
            }
        }

        Assert::notNull($reading->getReturn());
    }

    public function countsTheTerminatorOfAnAlreadyBufferedHead(): void
    {
        $wire = "GET / HTTP/1.1\r\nHost: example.test\r\n\r\n";
        $buffer = new Buffer();
        $buffer->write($wire . $wire);
        $source = new StringReader('');
        $limit = \strlen($wire);
        $reader = new HeadReader($buffer, $source, new Config(0, maxHeadBytes: $limit), 'http', null);
        Assert::notNull($reader->read(false));
        --$limit;
        $reader = new HeadReader($buffer, $source, new Config(0, maxHeadBytes: $limit), 'http', null);
        Expect::exception(MalformedMessage::class)->withMessage("The request head exceeds {$limit} bytes.");
        $reader->read(true);
    }

    public function rejectsAMethodThatFillsAnAlreadyBufferedHeadLimit(): void
    {
        $limit = 64;
        $buffer = new Buffer();
        $buffer->write(str_repeat('M', $limit) . " / HTTP/1.1\r\nHost: local\r\n\r\n");
        $source = new StringReader('');
        $reader = new HeadReader($buffer, $source, new Config(0, maxHeadBytes: $limit), 'http', null);

        $error = thrown(static fn() => $reader->read(true));

        Assert::instanceOf($error, MalformedMessage::class);
        Assert::same($error->status, Status::NOT_IMPLEMENTED);
        Assert::same($error->getMessage(), 'The request method exceeds the request head limit.');
    }

    public function reusesTheParsedHeadForTwoIdenticalBufferedRequests(): void
    {
        $wire = "GET /next HTTP/1.1\r\nHost: example.test\r\n\r\n";
        $buffer = new Buffer();
        $buffer->write($wire . $wire);
        $reader = new HeadReader($buffer, new StringReader(''), new Config(0), 'http', null);

        $first = $reader->read(false);

        Assert::notNull($first);
        Assert::same($reader->read(true), $first);
    }

    /**
     * @param positive-int $limit
     * @param positive-int $readSize
     */
    #[DataSet([64 * 1024, 16 * 1024])]
    #[DataSet([1024, 1024])]
    public function boundsTheInitialKeepAliveRead(int $limit, int $readSize): void
    {
        $wire = "GET / HTTP/1.1\r\nHost: example.test\r\n\r\n";
        $source = new StringReader($wire . str_repeat('x', 20 * 1024));
        $buffer = new Buffer();
        $reader = new HeadReader($buffer, $source, new Config(0, maxHeadBytes: $limit), 'http', null);

        Assert::notNull($reader->read(true));
        Assert::same($buffer->count(), $readSize - \strlen($wire));
    }

    public function aCleanEofBeforeAnyHeadReturnsNull(): void
    {
        $reader = new HeadReader(new Buffer(), new StringReader(''), new Config(0), 'http', null);

        Assert::null($reader->read(false));
    }

    public function aLongHeadIsNotReusedOnTheNextIdleRead(): void
    {
        $wire = "GET /long HTTP/1.1\r\nHost: example.test\r\nX-Pad: " . str_repeat('x', 1024) . "\r\n\r\n";
        $source = new TimedReader([[null, $wire], [null, $wire]]);
        $reader = new HeadReader(new Buffer(), $source, new Config(0), 'http', null);

        $first = $reader->read(true);
        $second = $reader->read(true);

        Assert::notNull($first);
        Assert::notNull($second);
        Assert::notSame($second, $first);
    }

    public function aLeadingEmptyLineCannotReuseTheCachedHead(): void
    {
        $head = "GET / HTTP/1.1\r\nHost: example.test";
        $end = "\r\n\r\n";
        $source = new TimedReader([[null, $head . $end], [null, $end . $head . $end]]);
        $reader = new HeadReader(new Buffer(), $source, new Config(0), 'http', null);
        Assert::notNull($reader->read(true));

        Expect::exception(MalformedMessage::class);
        $reader->read(true);
    }

    public function reusesSmallHeadsAndPreservesTheFollowingBytes(): void
    {
        $head = "GET /short HTTP/1.1\r\nHost: example.test\r\nX-Pad: ";
        $head .= str_repeat('x', 1024 - \strlen($head));
        $end = "\r\n\r\n";
        $large = $head . 'y';
        $buffer = new Buffer();
        $buffer->write($head . $end);
        $reader = new HeadReader(
            $buffer,
            new StringReader($head . $end . $large . $end . $large . $end . $head . $end),
            new Config(0),
            'https',
            null,
        );
        $first = $reader->read(false);
        \assert($first !== null);
        Assert::same($first->uri->getScheme(), 'https');
        Assert::same($reader->read(true), $first);
        $second = $reader->read(true);
        \assert($second !== null);
        Assert::same($second->headers->get('X-Pad'), $first->headers->get('X-Pad') . 'y');
        Assert::notSame($reader->read(true), $second);
        Assert::notSame($reader->read(true), $first);
        Assert::null($reader->read(true));
    }
}
