<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Http\BodyReader;
use Thesis\Http\BodyReader\File;
use Thesis\Http\Server\Internal\Http1\RequestHead;
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Http\Server\Stub\StubBodyReader;
use Thesis\Http\Status;
use Thesis\Io\Reader;
use Thesis\Io\WriteFailed;
use Thesis\Net\Socket;
use Thesis\Time\FrozenClock;
use function Thesis\Http\Server\Internal\Http1\requestHead;
use function Thesis\Http\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
#[Covers(ResponseWriter::class)]
final class ResponseWriterTest
{
    public function readsLocalFilesInSixteenKibibyteBlocks(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http-response-');
        \assert($path !== false);

        try {
            file_put_contents($path, str_repeat('x', 16_384) . 'tail');
            $file = new File($path);
            Assert::same(\strlen(ResponseWriter::readBody($file, null)), 16_384);
            Assert::same(ResponseWriter::readBody($file, null), 'tail');
        } finally {
            unlink($path);
        }
    }

    #[DataSet([8192, 8192, 2])]
    #[DataSet([8193, 8192, 3])]
    #[DataSet([8192, 8193, 3])]
    public function combinesAShortChunkWithAShortHead(int $headSize, int $firstSize, int $writes): void
    {
        $body = new StubBodyReader(new Reader\Bytes(''), null);
        $output = new RecordingWriter();
        $writer = new ResponseWriter($output, sec(1), null, new FrozenClock());
        $request = requestHead('GET / HTTP/1.1');
        $response = new Response(headers: ['X-Padding' => '']);
        [, $bytes] = $writer->encodeHead($response, $body, $request, true);
        $response = $response->withHeader('X-Padding', str_repeat('h', $headSize - \strlen($bytes)));
        [$head, $bytes] = $writer->encodeHead($response, $body, $request, true);
        $first = str_repeat('a', $firstSize);
        $writer->writeResponse($body, $head, $bytes, first: $first);
        Assert::same($output->writes, $writes);
        Assert::same($output->bytes, $bytes . dechex($firstSize) . "\r\n{$first}\r\n0\r\n\r\n");
    }

    public function limitsEachReadByTheSourceAndTheRemainingLength(): void
    {
        $payload = str_repeat('x', 65_537);
        $body = new StubBodyReader(new Reader\Bytes($payload), null);
        Assert::same(\strlen(ResponseWriter::readBody($body, null)), 65_536);
        Assert::same(ResponseWriter::readBody($body, null), 'x');
        Assert::same(ResponseWriter::readBody($body, null), '');

        $body = new StubBodyReader(new Reader\Bytes($payload), null);
        $body->isBuffered = false;
        Assert::same(\strlen(ResponseWriter::readBody($body, null)), 8192);
        Assert::same(ResponseWriter::readBody($body, remaining: 3, max: 4), 'xxx');
        Assert::same(ResponseWriter::readBody($body, remaining: 4, max: 3), 'xxx');
    }

    public function combinesTheHeadWithAtMostEightKibibytesOfAChunkedBody(): void
    {
        $payload = str_repeat('x', 8192);
        $body = new StubBodyReader(new Reader\Bytes($payload . 'y'), null);
        $output = new RecordingWriter();
        $writer = new ResponseWriter($output, sec(1), null, new FrozenClock());
        [$head, $bytes] = $writer->encodeHead(new Response(), $body, requestHead('GET / HTTP/1.1'), isPersistent: true);

        $writer->writeResponse($body, $head, $bytes, buffered: true);

        Assert::same($output->bytes, $bytes . "2000\r\n{$payload}\r\n1\r\ny\r\n0\r\n\r\n");
    }

    public function cachesAHeadOnlyUpToOneKibibyte(): void
    {
        $writer = new ResponseWriter(new RecordingWriter(), sec(1), null, new FrozenClock());
        $request = requestHead('GET / HTTP/1.1');
        $body = new BodyReader\Bytes('a');
        $response = new Response(headers: ['X-Pad' => '']);
        [, $bytes] = $writer->encodeHead($response, $body, $request, true);
        $pad = str_repeat('x', 1024 - \strlen($bytes));
        $response = $response->withHeader('X-Pad', $pad);
        [$first, $bytes] = $writer->encodeHead($response, $body, $request, true);
        Assert::same(\strlen($bytes), 1024);
        Assert::same($writer->encodeHead($response, $body, $request, true)[0], $first);
        $large = $response->withHeader('X-Pad', $pad . 'x');
        [$second] = $writer->encodeHead($large, $body, $request, true);
        Assert::notSame($writer->encodeHead($large, $body, $request, true)[0], $second);
    }

    public function reusesTheHeadForDistinctHeadersWithTheSameFields(): void
    {
        $writer = new ResponseWriter(new RecordingWriter(), sec(1), null, new FrozenClock());
        $request = requestHead('GET / HTTP/1.1');
        $first = new Response(headers: ['X-Tag' => ['a', 'b']], body: 'abc');
        $second = new Response(headers: ['X-Tag' => ['a', 'b']], body: 'xyz');
        Assert::notSame($first->headers, $second->headers);

        [$head] = $writer->encodeHead($first, $first->takeBody(), $request, isPersistent: true);
        [$cached] = $writer->encodeHead($second, $second->takeBody(), $request, isPersistent: true);

        Assert::same($cached, $head);
    }

    public function encodesAConnectResponseWithoutReplacingTheCachedGetHead(): void
    {
        $writer = new ResponseWriter(new RecordingWriter(), sec(1), null, new FrozenClock());
        $body = new BodyReader\Bytes('abc');
        $get = requestHead('GET / HTTP/1.1');
        $connect = RequestHead::parse("CONNECT example.test:443 HTTP/1.1\r\nHost: example.test:443");
        $response = new Response(Status::MULTIPLE_CHOICES);

        [$first] = $writer->encodeHead($response, $body, $get, isPersistent: true);
        [$tunnel] = $writer->encodeHead($response, $body, $connect, isPersistent: true);
        [$cached] = $writer->encodeHead($response, $body, $get, isPersistent: true);

        Assert::notSame($tunnel, $first);
        Assert::same($cached, $first);
    }

    public function writesToASocketWithoutSharedDeadlines(): void
    {
        [$socket, $peer] = Socket::pair();
        $writer = new ResponseWriter($socket, sec(1), null, new FrozenClock());

        try {
            $writer->write('body');

            Assert::same($peer->read(4), 'body');
        } finally {
            $socket->close();
            $peer->close();
        }
    }

    public function aPartialSocketWriteExpiresAtTheFirstWait(): void
    {
        [$socket, $peer] = Socket::pair();
        $writer = new ResponseWriter($socket, ZERO_DURATION, null, new FrozenClock());

        try {
            $error = thrown(static fn() => $writer->write(str_repeat('x', 2 * 1024 * 1024)));
            Assert::instanceOf($error, WriteFailed::class);
            Assert::true($socket->isClosed);
            Assert::same($peer->read(1), 'x');
        } finally {
            $socket->close();
            $peer->close();
        }
    }

    /**
     * @param positive-int $size
     */
    #[DataSet([16_383, true, 1])]
    #[DataSet([16_384, true, 1])]
    #[DataSet([16_385, true, 2])]
    #[DataSet([8, false, 2])]
    public function combinesOnlySmallBufferedBodiesWithTheHead(int $size, bool $buffered, int $writes): void
    {
        $payload = str_repeat('x', $size);
        $body = new StubBodyReader(new Reader\Bytes($payload), $size);
        $body->isBuffered = $buffered;
        $output = new RecordingWriter();
        $writer = new ResponseWriter($output, sec(1), null, new FrozenClock());
        [$head, $bytes] = $writer->encodeHead(new Response(), $body, requestHead('GET / HTTP/1.1'), isPersistent: true);
        $writer->writeResponse($body, $head, $bytes);

        Assert::same($output->bytes, $bytes . $payload);
        Assert::same($output->writes, $writes);
    }

    #[DataProvider('nextResponses')]
    public function cachedHeadMatchesAFreshEncoding(
        Response $next,
        RequestHead $request,
        bool $persistent,
        int $elapsed,
    ): void {
        $clock = new FrozenClock(new \DateTimeImmutable('@1000'));
        $writer = new ResponseWriter(new RecordingWriter(), sec(1), null, $clock);
        $fresh = new ResponseWriter(new RecordingWriter(), sec(1), null, $clock);
        $first = new Response(body: 'abc');
        $writer->encodeHead($first, $first->takeBody(), requestHead('GET / HTTP/1.1'), isPersistent: true);
        $clock->advance(sec($elapsed));
        $body = $next->takeBody();
        Assert::equals(
            actual: $writer->encodeHead($next, $body, $request, $persistent),
            expected: $fresh->encodeHead($next, $body, $request, $persistent),
        );
    }

    /**
     * @return iterable<string, array{Response, RequestHead, bool, int}>
     */
    public static function nextResponses(): iterable
    {
        $get = requestHead('GET / HTTP/1.1');
        yield 'status' => [new Response(201, body: 'xyz'), $get, true, 0];
        yield 'size' => [new Response(body: 'abcd'), $get, true, 0];
        yield 'headers' => [new Response(headers: ['vary' => 'origin'], body: 'abc'), $get, true, 0];
        yield 'trailers' => [new Response(body: new BodyReader\Bytes('abc', ['x-end' => 'y'])), $get, true, 0];
        yield 'response requests closure' => [new Response(body: 'abc'), $get, false, 0];
        yield 'request requests closure' => [new Response(body: 'abc'), requestHead('GET / HTTP/1.1', 'Connection: close'), true, 0];
        yield 'different version' => [new Response(body: 'abc'), requestHead('GET / HTTP/1.0', 'Connection: keep-alive'), true, 0];
        yield 'head method' => [new Response(body: 'abc'), requestHead('HEAD / HTTP/1.1'), true, 0];
        yield 'next second' => [new Response(body: 'abc'), $get, true, 1];
    }
}
