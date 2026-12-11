<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Config;
use Thesis\Io\Buffer;
use Thesis\Io\StringReader;
use function Thesis\Async\checkpoint;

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
