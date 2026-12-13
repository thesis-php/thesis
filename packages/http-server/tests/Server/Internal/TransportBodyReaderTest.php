<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\StringReader;
use function Thesis\Http\thrown;

#[Test]
#[Covers(TransportBodyReader::class)]
final class TransportBodyReaderTest
{
    public function collectsBufferedChunksWithinTheRemainingBodyBudget(): void
    {
        $buffer = new Buffer(bytes: "2\r\nab\r\n0\r\n\r\n");
        $chunks = new ChunkedReader($buffer, new StringReader(''));
        $body = new TransportBodyReader($chunks, continue: null, remaining: 2);

        Assert::null($body->tryReadBufferedBody(1));
        Assert::same($body->tryReadBufferedBody(3), 'ab');
        Assert::null($body->read(8192));
    }

    public function consumesOnlyOneBytePastTheBodyLimit(): void
    {
        $buffer = new Buffer(bytes: "4\r\nabcd\r\n0\r\n\r\n");
        $chunks = new ChunkedReader($buffer, new StringReader(''));
        $body = new TransportBodyReader($chunks, continue: null, remaining: 2);

        Assert::same($body->read(8192), 'ab');
        $error = thrown(static fn() => $body->read(8192));

        Assert::instanceOf($error, MalformedMessage::class);
        Assert::same($error->status, Status::CONTENT_TOO_LARGE);
        Assert::same($buffer->drain(), "d\r\n0\r\n\r\n");
        Assert::same(thrown(static fn() => $body->read(8192)), $error);
    }
}
