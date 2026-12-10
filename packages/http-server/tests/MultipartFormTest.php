<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Body\Chunks;
use Thesis\Http\Server\Internal\MultipartReader;
use Thesis\Http\Server\InvalidMultipartForm;
use Thesis\Http\Server\MultipartPart;
use Thesis\Http\Server\Request;
use function Thesis\Http\Server\Internal\collectBody;

#[Test]
#[Covers(Request::class)]
#[Covers(MultipartReader::class)]
#[Covers(MultipartPart::class)]
final class MultipartFormTest
{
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

    public function readsAFalseDelimiterWithoutWaitingForAnotherByte(): void
    {
        $body = new Chunks(static function () {
            yield "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n--a:bX";

            throw new \LogicException('The delimiter already has an invalid suffix.');
        });

        foreach (self::request($body)->body->readMultipartForm() as $part) {
            Assert::same($part->read(1), "\r");
            break;
        }
    }

    public function rejectsTruncationDuringAutomaticDiscard(): void
    {
        $request = self::request("--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\nunfinished");
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->body->readMultipartForm());
    }

    public function limitsPartHeaders(): void
    {
        $request = self::request("--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n--a:b--");
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->body->readMultipartForm(maxHeaderBytes: 16));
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
