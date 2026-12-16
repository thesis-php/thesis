<?php

declare(strict_types=1);

namespace Thesis\Http\Internal\Http1;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Thesis\Http\Headers;
use function Thesis\Http\failure;

#[Test]
final class FieldsTest
{
    public function writesMessageFieldsBeforeFramingAndConnectionOptions(): void
    {
        $headers = new Headers(['x-list' => ['a', 'b'], '1' => 'one']);
        $prefix = "X-List: a\r\nX-List: b\r\n1: one\r\n";
        Assert::same(
            Fields::format($headers, Version::Http10, Framing::Length, 12, true, ['chat', 'HTTP/2']),
            $prefix . "Content-Length: 12\r\nUpgrade: chat, HTTP/2\r\nConnection: keep-alive, upgrade\r\n\r\n",
        );
        Assert::same(
            Fields::format($headers, Version::Http11, Framing::Chunked, null, false, []),
            $prefix . "Transfer-Encoding: chunked\r\nConnection: close\r\n\r\n",
        );
        Assert::same(Fields::format($headers, Version::Http11, Framing::None, null, true, []), $prefix . "\r\n");
        Assert::same(Fields::format($headers, Version::Http10, Framing::UntilClose, null, false, []), $prefix . "\r\n");
    }

    /**
     * @param list<string> $fields
     */
    #[DataProvider('connections')]
    public function tellsWhetherConnectionStaysOpen(Version $version, array $fields, bool $isPersistent): void
    {
        $head = Fields::parse($fields, $version, 100);

        Assert::same($head->isPersistent, $isPersistent);
        Assert::false($head->toHeaders()->has('connection'));
    }

    /**
     * @return iterable<string, array{Version, list<string>, bool}>
     */
    public static function connections(): iterable
    {
        yield 'HTTP/1.1 by default' => [Version::Http11, [], true];
        yield 'HTTP/1.1 close' => [Version::Http11, ['Connection: close'], false];
        yield 'HTTP/1.1 Close' => [Version::Http11, ['Connection: Close'], false];
        yield 'HTTP/1.1 keep-alive' => [Version::Http11, ['Connection: keep-alive'], true];
        yield 'HTTP/1.1 close among options' => [Version::Http11, ['Connection: keep-alive, close'], false];
        yield 'HTTP/1.1 close on second line' => [Version::Http11, ['Connection: x-a', 'Connection: close'], false];
        yield 'HTTP/1.1 close among empty elements' => [Version::Http11, ['Connection: , ,close,'], false];
        yield 'HTTP/1.1 other option' => [Version::Http11, ['Connection: upgrade'], true];
        yield 'HTTP/1.0 by default' => [Version::Http10, [], false];
        yield 'HTTP/1.0 keep-alive' => [Version::Http10, ['Connection: keep-alive'], true];
        yield 'HTTP/1.0 Keep-Alive' => [Version::Http10, ['Connection: Keep-Alive'], true];
        yield 'HTTP/1.0 close' => [Version::Http10, ['Connection: close'], false];
        yield 'HTTP/1.0 keep-alive and close' => [Version::Http10, ['Connection: keep-alive, close'], false];
        yield 'HTTP/1.0 other option' => [Version::Http10, ['Connection: upgrade'], false];
    }

    public function detectsBothSourcesOfTrailers(): void
    {
        Assert::false(Fields::hasTrailers(new Headers(), false));
        Assert::true(Fields::hasTrailers(new Headers(), true));
        Assert::true(Fields::hasTrailers(new Headers(['Trailer' => 'x-end']), false));
    }

    public function acceptsOnlyRepresentationLengthAmongConnectionFields(): void
    {
        foreach (['content-length', 'transfer-encoding', 'connection', 'keep-alive', 'upgrade'] as $name) {
            $fields = new Headers([$name => '1']);
            $message = "The header \"{$name}\" belongs to an HTTP/1.1 connection and is written by the codec.";
            Assert::same(failure(static fn() => Fields::assertEndToEnd($fields)), $message);
            Assert::same(
                failure(static fn() => Fields::assertEndToEnd($fields, true)),
                $name === 'content-length' ? null : $message,
            );
        }
        Assert::same(
            failure(static fn() => Fields::assertEndToEnd(new Headers(['Content-Length' => '-1']), true)),
            'Content-Length must be one number of at most 18 digits, got "-1".',
        );
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('malformedFields')]
    #[DataProvider('ambiguousFramings')]
    public function rejectsInvalidFields(array $lines, string $expected, Version $version = Version::Http11): void
    {
        Assert::same(rejection(static fn() => Fields::parse($lines, $version, 100)), $expected);
    }

    public function separatesBodyLengthAndConnectionOptionsFromEndToEndHeaders(): void
    {
        $fields = Fields::parse([
            'Host: example.org',
            'Content-Length: 999999999999999999',
            'Connection: X-Hop, upgrade',
            'X-Hop: a',
            'Upgrade: websocket, HTTP/2',
            'X-Value:first',
            'X-Value: second',
        ], Version::Http11, 7);
        Assert::same($fields->contentLength, 999_999_999_999_999_999);
        Assert::false($fields->isChunked);
        Assert::true($fields->isPersistent);
        Assert::same($fields->upgrade, ['websocket', 'HTTP/2']);
        Assert::same($fields->toHeaders()->toArray(), ['host' => ['example.org'], 'x-value' => ['first', 'second']]);
        Assert::same($fields->toHeaders(withoutHost: true)->toArray(), ['x-value' => ['first', 'second']]);
    }

    public function acceptsOneChunkedCodingRegardlessOfCaseOrEmptyListElements(): void
    {
        foreach (['chunked', 'Chunked', ', CHUNKED,'] as $value) {
            $fields = Fields::parse(["Transfer-Encoding: {$value}"], Version::Http11, 1);
            Assert::true($fields->isChunked);
            Assert::same($fields->toHeaders()->toArray(), []);
        }
    }

    public function requiresAnUpgradeOptionAndLimitsAllReceivedFieldLines(): void
    {
        $lines = ['Connection: keep-alive', 'Upgrade: chat'];
        Assert::same(Fields::parse($lines, Version::Http11, 2)->upgrade, []);
        Assert::same(
            rejection(static fn() => Fields::parse($lines, Version::Http11, 1)),
            '431: A message must have at most 1 fields, got 2.',
        );
    }

    /**
     * @return iterable<string, array{list<string>, string, 2?: Version}>
     */
    public static function malformedFields(): iterable
    {
        $line = '400: A field line must be a token, a colon and a value, got %s.';
        $value = '400: A value of the field "X" must have no control characters, got %s.';

        yield 'no colon' => [['X'], \sprintf($line, '"X"')];
        yield 'empty name' => [[': value'], \sprintf($line, '": value"')];
        yield 'space before colon' => [['X : value'], \sprintf($line, '"X : value"')];
        yield 'tab before colon' => [["X\t: value"], \sprintf($line, '"X\t: value"')];
        yield 'folded line' => [['X: a', ' b'], \sprintf($line, '" b"')];
        yield 'line folded by tab' => [['X: a', "\tb: c"], \sprintf($line, '"\tb: c"')];
        yield 'name above ASCII' => [["X\xC3\xA9: a"], \sprintf($line, '"X\303\251: a"')];
        yield 'empty line' => [['X: a', '', 'Y: b'], \sprintf($line, '""')];
        yield 'empty line at end' => [['X: a', ''], \sprintf($line, '""')];
        yield 'bare LF between fields' => [["X: a\nY: b"], \sprintf($value, '"a\nY: b"')];
        yield 'bare CR in value' => [["X: a\rb"], \sprintf($value, '"a\rb"')];
        yield 'NUL in value' => [["X: a\0b"], \sprintf($value, '"a\000b"')];
        yield 'leading NUL after tab' => [["X:\t\0a "], \sprintf($value, '"\000a"')];
        yield 'trailing CR before tab' => [["X: a\r\t"], \sprintf($value, '"a\r"')];
        yield 'DEL in value' => [["X: a\x7F"], \sprintf($value, '"a\177"')];
        yield 'invalid upgrade protocol' => [
            ['Connection: upgrade', 'Upgrade: example/1/2'],
            '400: An Upgrade protocol must be a token with an optional token version, got "example/1/2".',
        ];
        yield 'option of connection with space' => [
            ['Connection: keep alive'],
            '400: A Connection option must be a token, got "keep alive".',
        ];
    }

    /**
     * @return iterable<string, array{list<string>, string, 2?: Version}>
     */
    public static function ambiguousFramings(): iterable
    {
        $length = '400: Content-Length must be one number of at most 18 digits, got %s.';
        $coding = '400: Transfer-Encoding must be "chunked", got %s.';
        yield 'two lines with a preceding coding' => [
            ['Transfer-Encoding: gzip', 'Transfer-Encoding: Chunked'],
            '501: Transfer-Encoding must be "chunked", got "gzip, Chunked".',
        ];

        yield 'length and chunks' => [
            ['Content-Length: 5', 'Transfer-Encoding: chunked'],
            '400: A message must not have both Content-Length and Transfer-Encoding.',
        ];
        yield 'chunks and length' => [
            ['Transfer-Encoding: chunked', 'Content-Length: 0'],
            '400: A message must not have both Content-Length and Transfer-Encoding.',
        ];
        yield 'length with unsupported coding' => [
            ['Content-Length: 0', 'Transfer-Encoding: gzip'],
            '400: A message must not have both Content-Length and Transfer-Encoding.',
        ];
        yield 'two lengths' => [['Content-Length: 5', 'Content-Length: 6'], \sprintf($length, '"5, 6"')];
        yield 'same length twice' => [['Content-Length: 5', 'content-length: 5'], \sprintf($length, '"5, 5"')];
        yield 'list of lengths' => [['Content-Length: 5, 5'], \sprintf($length, '"5, 5"')];
        yield 'empty length' => [['Content-Length:'], \sprintf($length, '""')];
        yield 'plus' => [['Content-Length: +5'], \sprintf($length, '"+5"')];
        yield 'minus' => [['Content-Length: -5'], \sprintf($length, '"-5"')];
        yield 'hexadecimal' => [['Content-Length: 0x5'], \sprintf($length, '"0x5"')];
        yield 'fraction' => [['Content-Length: 5.0'], \sprintf($length, '"5.0"')];
        yield 'exponent' => [['Content-Length: 1e3'], \sprintf($length, '"1e3"')];
        yield 'space inside' => [['Content-Length: 5 5'], \sprintf($length, '"5 5"')];
        yield 'letter after' => [['Content-Length: 5a'], \sprintf($length, '"5a"')];
        yield 'nineteen digits' => [
            ['Content-Length: 1000000000000000000'],
            \sprintf($length, '"1000000000000000000"'),
        ];
        yield 'other coding' => [['Transfer-Encoding: gzip'], \sprintf($coding, '"gzip"')];
        yield 'coding before chunked' => [
            ['Transfer-Encoding: gzip, chunked'],
            '501: Transfer-Encoding must be "chunked", got "gzip, chunked".',
        ];
        yield 'chunked twice' => [
            ['Transfer-Encoding: chunked, chunked'],
            \sprintf($coding, '"chunked, chunked"'),
        ];
        yield 'chunked on two lines' => [
            ['Transfer-Encoding: chunked', 'Transfer-Encoding: chunked'],
            \sprintf($coding, '"chunked, chunked"'),
        ];
        yield 'chunked with space inside' => [['Transfer-Encoding: chun ked'], \sprintf($coding, '"chun ked"')];
        yield 'chunked with tab before' => [["Transfer-Encoding: \x0Bchunked"], \sprintf(
            '400: A value of the field "Transfer-Encoding" must have no control characters, got %s.',
            '"\vchunked"',
        )];
        yield 'empty coding' => [['Transfer-Encoding:'], \sprintf($coding, '""')];
        yield 'chunked in HTTP/1.0' => [
            ['Transfer-Encoding: chunked'],
            '400: An HTTP/1.0 message must not have Transfer-Encoding.',
            Version::Http10,
        ];
        yield 'other coding in HTTP/1.0' => [
            ['Transfer-Encoding: gzip'],
            '400: An HTTP/1.0 message must not have Transfer-Encoding.',
            Version::Http10,
        ];
    }
}
