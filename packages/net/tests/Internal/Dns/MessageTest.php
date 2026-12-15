<?php

declare(strict_types=1);

namespace Thesis\Net\Internal\Dns;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Net\DnsFailed;

#[Test]
final class MessageTest
{
    public function encodesAQuery(): void
    {
        $query = Message::query(0xABCD, 'db.test', Message::AAAA);

        Assert::same(bin2hex($query), 'abcd01000001000000000000026462047465737400001c0001');
    }

    public function rejectsAnEmptyLabel(): void
    {
        Expect::exception(DnsFailed::class)->withMessage('"db..test" is not a valid host name.');

        Message::query(1, 'db..test', Message::A);
    }

    public function takesTheLongestName(): void
    {
        $label = str_repeat('a', 63);

        $query = Message::query(1, "{$label}.{$label}.{$label}." . str_repeat('b', 61), Message::A);

        Assert::same(\strlen($query), 12 + 255 + 4);
    }

    public function rejectsALongName(): void
    {
        $label = str_repeat('a', 63);
        Expect::exception(DnsFailed::class);

        Message::query(1, "{$label}.{$label}.{$label}." . str_repeat('b', 62), Message::A);
    }

    public function rejectsALongLabel(): void
    {
        Expect::exception(DnsFailed::class);

        Message::query(1, str_repeat('a', 64) . '.test', Message::A);
    }

    public function takesTheAddressesOfTheTypeAskedFor(): void
    {
        $response = Message::parse(
            bytes: self::bytes(
                'abcd8180000100030000000002646204746573740000010001'
                // CNAME to x.test, ttl 300
                . 'c00c000500010000012c00080178047465737400'
                // A 10.0.0.1, ttl 30
                . 'c00c000100010000001e00040a000001'
                // A 10.0.0.2, ttl 60
                . 'c00c000100010000003c00040a000002',
            ),
            query: Message::query(0xABCD, 'db.test', Message::A),
        );

        Assert::same($response?->rcode, Message::NOERROR);
        Assert::same($response->addresses, ['10.0.0.1', '10.0.0.2']);
        Assert::same($response->ttl, 30);
    }

    public function skipsTheRecordsOfAnotherTypeOrClass(): void
    {
        $response = Message::parse(
            bytes: self::bytes(
                'abcd8180000100030000000002646204746573740000010001'
                // type 99 of 4 bytes
                . 'c00c006300010000000100040a000009'
                // A of class CH
                . 'c00c000100030000003c00040a000008'
                . 'c00c00010001ffffffff00040a000001',
            ),
            query: Message::query(0xABCD, 'db.test', Message::A),
        );

        Assert::same($response?->addresses, ['10.0.0.1']);
        Assert::same($response->ttl, 0xFF_FF_FF_FF);
    }

    public function skipsTheOwnerNamesOfAnyForm(): void
    {
        $response = Message::parse(
            bytes: self::bytes(
                'abcd8180000100030000000002646204746573740000010001'
                // db.test without compression
                . '026462047465737400000100010000003c00040a000001'
                // a pointer beyond the first 256 bytes
                . 'c10c000100010000003c00040a000002'
                // a label of 63 bytes before a pointer
                . '3f' . str_repeat('61', 63) . 'c00c000100010000003c00040a000003',
            ),
            query: Message::query(0xABCD, 'db.test', Message::A),
        );

        Assert::same($response?->addresses, ['10.0.0.1', '10.0.0.2', '10.0.0.3']);
    }

    public function hasNoTtlWithoutAddresses(): void
    {
        $response = Message::parse(
            bytes: self::bytes(
                'abcd8180000100010000000002646204746573740000010001'
                // CNAME to x.test, ttl 300
                . 'c00c000500010000012c00080178047465737400',
            ),
            query: Message::query(0xABCD, 'db.test', Message::A),
        );

        Assert::same($response?->addresses, []);
        Assert::same($response->ttl, 0);
    }

    public function matchesTheQuestionWhateverTheCase(): void
    {
        $query = Message::query(1, 'db.test', Message::A);

        $response = Message::parse(self::bytes('00018180000100000000000002446204546573740000010001'), $query);

        Assert::notNull($response);
    }

    public function ignoresAnAnswerWithAnotherId(): void
    {
        $query = Message::query(2, 'test', Message::A);

        Assert::null(Message::parse(self::bytes('00018180000100000000000004746573740000010001'), $query));
    }

    public function ignoresAnAnswerToAnotherName(): void
    {
        $query = Message::query(1, 'best', Message::A);

        Assert::null(Message::parse(self::bytes('00018180000100000000000004746573740000010001'), $query));
    }

    public function ignoresAnAnswerToAnotherType(): void
    {
        $query = Message::query(1, 'test', Message::AAAA);

        Assert::null(Message::parse(self::bytes('00018180000100000000000004746573740000010001'), $query));
    }

    public function takesAnErrorWithoutTheQuestion(): void
    {
        $query = Message::query(1, 'test', Message::A);

        $response = Message::parse(self::bytes('000181820000000000000000'), $query);

        Assert::same($response?->rcode, 2);
        Assert::same($response->addresses, []);
        Assert::same($response->ttl, 0);
    }

    public function stopsAtTheTruncatedFlag(): void
    {
        $query = Message::query(1, 'test', Message::A);

        $response = Message::parse(self::bytes('00018380000100000000000004746573740000010001'), $query);

        Assert::true($response?->isTruncated);
        Assert::same($response->addresses, []);
        Assert::same($response->ttl, 0);
    }

    public function rejectsATruncatedMessage(): void
    {
        $query = Message::query(1, 'test', Message::A);
        Expect::exception(DnsFailed::class)->withMessage('Malformed response.');

        Message::parse(self::bytes('00018180000100010000000004746573740000010001c00c0001'), $query);
    }

    public function rejectsMultipleQuestions(): void
    {
        $query = Message::query(1, 'test', Message::A);
        Expect::exception(DnsFailed::class)->withMessage('Malformed response: 2 questions.');

        Message::parse(self::bytes('000181800002000000000000'), $query);
    }

    public function rejectsAnInvalidOwnerLabel(): void
    {
        $query = Message::query(1, 'test', Message::A);
        Expect::exception(DnsFailed::class)->withMessage('Malformed response: a bad label.');

        Message::parse(self::bytes('0001818000010001000000000474657374000001000140'), $query);
    }

    public function rejectsAQuery(): void
    {
        $query = Message::query(1, 'test', Message::A);
        Expect::exception(DnsFailed::class)->withMessage('Malformed response: a query.');

        Message::parse($query, $query);
    }

    private static function bytes(string $hex): string
    {
        $bytes = hex2bin($hex);
        \assert($bytes !== false);

        return $bytes;
    }
}
