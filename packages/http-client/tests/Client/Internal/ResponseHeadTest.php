<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Internal\Http1\Framing;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Io\Buffer;
use Thesis\Io\ReadFailed;
use Thesis\Io\StringReader;

#[Test]
final class ResponseHeadTest
{
    public function anEmptyConnectionIsDistinguishedFromATruncatedHead(): void
    {
        Expect::exception(ReadFailed::class)->withMessage('The peer closed the connection before sending a response.');
        ResponseHead::read(new Buffer(), new StringReader(''), 'GET', 128);
    }

    #[DataSet(['HTTP/1.'])]
    #[DataSet(["HTTP/1.1 103\r\n\r\n"])]
    public function requiresAFinalCompleteHead(string $wire): void
    {
        Expect::exception(MalformedMessage::class)->withMessage('The connection ended in a response head.');
        ResponseHead::read(new Buffer(), new StringReader($wire), 'GET', 128);
    }

    #[DataSet(['HTTP/1.2 200'])]
    #[DataSet(['HTTP/1.1 2000'])]
    #[DataSet(['HTTP/1.1 20X'])]
    #[DataSet(['HTTP/1.1 001'])]
    #[DataSet(["HTTP/1.1 200 Several words\x01"])]
    public function rejectsAMalformedStatusLine(string $line): void
    {
        Expect::exception(MalformedMessage::class);
        ResponseHead::parse($line, 'GET');
    }

    #[DataSet([199, 'Transfer-Encoding: chunked'])]
    #[DataSet([204, 'Content-Length: 0'])]
    public function rejectsFramingOnBodylessStatuses(int $status, string $field): void
    {
        Expect::exception(MalformedMessage::class)->withMessage("Status {$status} forbids response body framing.");
        ResponseHead::parse("HTTP/1.1 {$status}\r\n{$field}", 'GET');
    }

    public function rejectsAnInformationalHeadThatUsesTheWholeBudget(): void
    {
        $head = "HTTP/1.1 103\r\n\r\n";
        $limit = \strlen($head);
        Expect::exception(MalformedMessage::class)->withMessage("The response heads exceed {$limit} bytes.");
        ResponseHead::read(new Buffer(), new StringReader($head), 'GET', $limit);
    }

    /**
     * @param non-empty-string $method
     */
    #[DataProvider('responses')]
    public function determinesFramingFromStatusAndMethod(
        string $method,
        string $bytes,
        Framing $framing,
        ?int $length,
        ?string $declared,
        bool $persistent,
    ): void {
        $parsed = ResponseHead::parse($bytes, $method);
        Assert::same($parsed->framing, $framing);
        Assert::same($parsed->length, $length);
        Assert::same($parsed->headers->get('Content-Length'), $declared);
        Assert::same($parsed->isPersistent, $persistent);
    }

    /**
     * @return iterable<string, array{non-empty-string, string, Framing, ?int, ?string, bool}>
     */
    public static function responses(): iterable
    {
        yield 'informational' => ['GET', 'HTTP/1.1 199', Framing::None, 0, null, true];
        yield 'no content' => ['GET', 'HTTP/1.1 204', Framing::None, 0, null, true];
        yield 'not modified' => ['GET', "HTTP/1.1 304\r\nContent-Length: 12", Framing::None, 0, '12', true];
        yield 'head' => ['HEAD', "HTTP/1.1 200\r\nContent-Length: 12", Framing::None, 0, '12', true];
        yield 'tunnel' => ['CONNECT', 'HTTP/1.1 299', Framing::None, 0, null, true];
        yield 'refused tunnel' => ['CONNECT', 'HTTP/1.1 300', Framing::UntilClose, null, null, false];
        yield 'explicit length' => ['GET', "HTTP/1.0 200\r\nContent-Length: 12", Framing::Length, 12, '12', false];
        yield 'chunks' => ['GET', "HTTP/1.1 200\r\nTransfer-Encoding: chunked", Framing::Chunked, null, null, true];
    }

    public function sharesOneByteBudgetAcrossInformationalAndFinalHeads(): void
    {
        $heads = "HTTP/1.1 103\r\n\r\nHTTP/1.1 101\r\n\r\n";
        $parsed = ResponseHead::read(new Buffer(), new StringReader($heads), 'GET', \strlen($heads));
        Assert::same($parsed->status, 101);

        $limit = \strlen($heads) - 1;
        Expect::exception(MalformedMessage::class)->withMessage("The response heads exceed {$limit} bytes.");
        ResponseHead::read(new Buffer(), new StringReader($heads), 'GET', $limit);
    }
}
