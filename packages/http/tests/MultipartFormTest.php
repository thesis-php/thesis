<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Body\IterableBody;
use Thesis\Http\Server\Internal\MultipartReader;
use Thesis\Http\Server\InvalidMultipartForm;
use Thesis\Http\Server\MultipartPart;
use Thesis\Http\Server\Request;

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
            $request = self::request(new IterableBody(str_split($bytes, $size)));
            $values = [];

            foreach ($request->takeMultipartForm() as $part) {
                if ($part->name === 'file') {
                    Assert::same($part->filename, 'my;file');
                    Assert::same($part->contentType, 'image/png');
                    Assert::same($part->read(1), 'f');

                    continue;
                }

                $values[] = [$part->name, $part->readAll()];
            }

            Assert::same($values, [['tag', ''], ['tag', "valid\0\r\n--a:bX\r\n--a:b--invalid"]]);
        }
    }

    public function takesTheBodyBeforeIteration(): void
    {
        $request = self::request('--a:b--');
        $request->takeMultipartForm();
        Expect::exception(\LogicException::class);
        $request->takeBody();
    }

    public function yieldsPayloadBeforeAskingForMoreBytes(): void
    {
        $body = new IterableBody(static function () {
            yield "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\nA";

            throw new \LogicException('The consumer has not requested more payload.');
        });

        foreach (self::request($body)->takeMultipartForm() as $part) {
            Assert::same($part->read(8192), 'A');
            break;
        }
    }

    public function readsAFalseDelimiterWithoutWaitingForAnotherByte(): void
    {
        $body = new IterableBody(static function () {
            yield "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n--a:bX";

            throw new \LogicException('The delimiter already has an invalid suffix.');
        });

        foreach (self::request($body)->takeMultipartForm() as $part) {
            Assert::same($part->read(1), "\r");
            break;
        }
    }

    public function rejectsTruncationDuringAutomaticDiscard(): void
    {
        $request = self::request("--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\nunfinished");
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->takeMultipartForm());
    }

    public function limitsPartHeaders(): void
    {
        $request = self::request("--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n--a:b--");
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->takeMultipartForm(maxHeaderBytes: 16));
    }

    public function limitsPartCount(): void
    {
        $part = "--a:b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n";
        $request = self::request($part . $part . '--a:b--');
        Expect::exception(InvalidMultipartForm::class);
        iterator_to_array($request->takeMultipartForm(maxParts: 1));
    }

    private static function request(string|Body $body): Request
    {
        return new Request('test', 'POST', '/', ['Content-Type' => 'multipart/form-data; boundary="a:b"'], $body);
    }
}
