<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Http\Server\Internal\MultipartReader;
use Thesis\Http\Server\InvalidMultipartForm;
use Thesis\Http\Server\MultipartPart;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Stub\CallbackReader;
use Thesis\Http\Server\Stub\StubBodyReader;
use Thesis\Io\StreamClosed;
use function Thesis\Http\Internal\collectBody;

#[Test]
#[Covers(Request::class)]
#[Covers(MultipartReader::class)]
#[Covers(MultipartPart::class)]
final class MultipartFormTest
{
    #[DataSet(['!end'])]
    #[DataSet(['start!'])]
    #[DataSet(['trailing '])]
    #[DataSet([''])]
    public function rejectsInvalidQuotedBoundariesBeforeReading(string $boundary): void
    {
        $body = new Chunks(['unread']);
        $request = new Request('POST', '/', ['Content-Type' => "multipart/form-data; boundary=\"{$boundary}\""], $body);
        Assert::same(thrown($request->body->readMultipartForm(...))->getMessage(), 'Invalid multipart boundary.');
        Expect::exception(StreamClosed::class);
        $body->read(1);
    }

    public function limitsBoundariesToSeventyBytes(): void
    {
        $boundary = str_repeat('z', 70);
        $type = 'multipart/form-data; boundary=' . $boundary;
        $request = new Request('POST', '/', ['Content-Type' => $type], "--{$boundary}--");
        Assert::same(iterator_to_array($request->body->readMultipartForm()), []);
        $request = new Request('POST', '/', ['Content-Type' => $type . 'z']);
        Expect::exception(InvalidMultipartForm::class)->withMessage('Invalid multipart boundary.');
        $request->body->readMultipartForm();
    }

    public function discardingAnUnstartedIteratorClosesItsSource(): void
    {
        $body = new Chunks(['unread']);
        $parts = self::request($body)->body->readMultipartForm();
        unset($parts);
        Expect::exception(StreamClosed::class);
        $body->read(1);
    }

    public function acceptsExactlyOneKibibyteOfDelimiterPadding(): void
    {
        $padding = str_repeat(" \t", 512);
        Assert::same(iterator_to_array(self::request("--a:b--{$padding}\r\n")->body->readMultipartForm()), []);
        Expect::exception(InvalidMultipartForm::class)->withMessage('The multipart delimiter padding exceeds 1024 bytes.');
        iterator_to_array(self::request("--a:b--{$padding} \r\n")->body->readMultipartForm());
    }

    public function abandoningThePartsClosesTheOwnedBody(): void
    {
        $body = new Chunks(["--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n", 'first', 'second']);
        $parts = self::request($body)->body->readMultipartForm();
        $retained = null;

        foreach ($parts as $part) {
            Assert::same($part->name, 'x');
            $retained = $part;
            break;
        }
        unset($parts);
        \assert($retained instanceof MultipartPart);
        Assert::same(thrown(static fn() => $retained->read(1))->getMessage(), 'The multipart form is closed.');
        Expect::exception(StreamClosed::class);
        $body->read(1);
    }

    public function streamsRepeatedFieldsAndSkipsAnUnreadFile(): void
    {
        $field = "Content-Disposition: form-data; name=tag\r\n\r\n";
        $bytes = "preamble\r\n--a:b\r\n{$field}\r\n--a:b\r\n"
            . "Content-Disposition: form-data; name=file; filename=\"my;file\"\r\nContent-Type: image/png\r\n\r\n"
            . "file payload\r\n--a:b\r\n{$field}valid\0\r\n--a:bX\r\n--a:b--invalid\r\n--a:b-- \r\nepilogue";

        foreach ([1, 2, 5, 8192] as $size) {
            $request = self::request(new Chunks(str_split($bytes, $size)));
            $values = [];

            foreach ($request->body->readMultipartForm() as $part) {
                if ($part->name === 'file') {
                    Assert::same($part->filename, 'my;file');
                    Assert::same($part->contentType, 'image/png');
                    Assert::same($part->read(1), 'f');

                    continue;
                }

                $values[] = [$part->name, collectBody($part)];
            }

            Assert::same($values, [['tag', ''], ['tag', "valid\0\r\n--a:bX\r\n--a:b--invalid"]]);
        }
    }

    public function consumesTheEpilogueBeforeExposingTrailers(): void
    {
        $trailers = new Headers(['x-end' => 'yes']);
        $body = new Chunks(static function () use ($trailers) {
            yield "--a:b--\r\n";
            yield 'epilogue';

            return $trailers;
        });
        $request = self::request($body);

        Assert::same(iterator_to_array($request->body->readMultipartForm()), []);
        Assert::same($request->body->trailers(), $trailers);
    }

    public function takesTheBodyBeforeIteration(): void
    {
        $request = self::request('--a:b--');
        $request->body->readMultipartForm();
        Expect::exception(\LogicException::class);
        $request->body->getIterator();
    }

    public function yieldsPayloadBeforeAskingForMoreBytes(): void
    {
        $body = new Chunks(static function () {
            yield "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\nA";

            throw new \LogicException('The consumer has not requested more payload.');
        });

        foreach (self::request($body)->body->readMultipartForm() as $part) {
            Assert::same($part->read(8192), 'A');
            break;
        }
    }

    #[DataSet(['X'], 'invalid delimiter suffix')]
    #[DataSet(['-X'], 'invalid closing suffix')]
    public function readsAFalseDelimiterWithoutWaitingForAnotherByte(string $suffix): void
    {
        $body = new Chunks(static function () use ($suffix) {
            yield "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n--a:b{$suffix}";

            throw new \LogicException('The delimiter already has an invalid suffix.');
        });

        foreach (self::request($body)->body->readMultipartForm() as $part) {
            Assert::same($part->read(1), "\r");
            break;
        }
    }

    public function endsTheCurrentPartBeforeReadingTheNextPart(): void
    {
        $body = new Chunks(static function () {
            yield "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\npayload\r\n--a:b\r\n";

            throw new \LogicException('The consumer has not requested the next part.');
        });

        foreach (self::request($body)->body->readMultipartForm() as $part) {
            Assert::same(collectBody($part), 'payload');
            break;
        }
    }

    public function rejectsTruncationDuringAutomaticDiscard(): void
    {
        $request = self::request("--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\nunfinished");
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->body->readMultipartForm());
    }

    public function retainsEofWhenTheSourceReleasesItself(): void
    {
        $reads = 0;
        $source = new CallbackReader(static function () use (&$reads) {
            return match (++$reads) {
                1 => "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\npayload\r\n--a:b",
                2 => null,
                default => throw new StreamClosed('The source has released its stream.'),
            };
        });
        $body = new StubBodyReader($source, size: null);

        Expect::exception(InvalidMultipartForm::class)->withMessage('Unexpected end of multipart form.');
        iterator_to_array(self::request($body)->body->readMultipartForm());
    }

    public function limitsPartHeaders(): void
    {
        $head = "Content-Disposition: Form-Data ; NAME=x\r\n\r\n";
        $message = "--a:b\r\n{$head}payload\r\n--a:b--";

        foreach ([1, 2, 3, 4] as $pieceSize) {
            $request = self::request(new Chunks(str_split($message, $pieceSize)));
            $names = [];

            foreach ($request->body->readMultipartForm(maxParts: 1, maxHeaderBytes: \strlen($head)) as $part) {
                $names[] = $part->name;
                Assert::same(collectBody($part), 'payload');
            }
            Assert::same($names, ['x']);
        }

        $request = self::request($message);
        Expect::exception(InvalidMultipartForm::class)->withMessage('The multipart headers exceed their byte limit.');
        iterator_to_array($request->body->readMultipartForm(maxHeaderBytes: \strlen($head) - 1));
    }

    public function stopsReadingWhenUnterminatedPartHeadersReachTheByteLimit(): void
    {
        $head = 'Content-Disposition: form-data; name=x';
        $body = new Chunks(static function () use ($head) {
            yield "--a:b\r\n{$head}";

            throw new \LogicException('The part headers already exhausted the byte limit.');
        });

        Expect::exception(InvalidMultipartForm::class)->withMessage('The multipart headers exceed their byte limit.');
        iterator_to_array(self::request($body)->body->readMultipartForm(maxHeaderBytes: \strlen($head)));
    }

    public function rejectsAnEmptyPartHeaderBlock(): void
    {
        $body = new Chunks(["--a:b\r\n", "\r\n\r\npayload\r\n--a:b--"]);

        Expect
            ::exception(InvalidMultipartForm::class)
            ->withMessage('A field line must be a token, a colon and a value, got "".')
        ;
        iterator_to_array(self::request($body)->body->readMultipartForm());
    }

    public function requiresANameOnEveryPart(): void
    {
        $request = self::request("--a:b\r\nContent-Disposition: form-data\r\n\r\nvalue\r\n--a:b--");
        Expect::exception(InvalidMultipartForm::class)->withMessage('A multipart field needs a name.');
        iterator_to_array($request->body->readMultipartForm());
    }

    public function limitsPartCount(): void
    {
        $part = "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n";
        $request = self::request($part . $part . '--a:b--');
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->body->readMultipartForm(maxParts: 1));
    }

    private static function request(string|BodyReader $body): Request
    {
        return new Request('POST', '/', ['Content-Type' => 'multipart/form-data; boundary="a:b"'], $body);
    }
}
