<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Middleware\Internal;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Uri\Rfc3986\Uri;

#[Test]
final class StoredCookieTest
{
    #[DataProvider('expiryDates')]
    public function interpretsExpiryInUtc(string $date, ?string $expected): void
    {
        $cookie = StoredCookie::parse("id=v; Expires={$date}", new Uri('https://example.test/'), 10);
        Assert::notNull($cookie);
        Assert::same($cookie->expires, $expected === null ? null : new \DateTimeImmutable($expected)->getTimestamp());
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function expiryDates(): iterable
    {
        foreach (['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'] as $month) {
            yield $month => ["23:59:59, 09-{$month}-69", "9 {$month} 2069 23:59:59 UTC"];
        }
        yield 'year pivot' => ['01 January 70 00:00:00', '1970-01-01 00:00:00 UTC'];
        yield 'oldest year' => ['01 Jul 1601 01:02:03', '1601-07-01 01:02:03 UTC'];
        yield 'three digit year' => ['01 Jan 100 00:00:00', null];
        yield 'ignore a year without leading digits' => ['01 Jan x2020 00:00:00', null];
        yield 'only the leading digits give the day and year' => ['02e2 Jan 2000e2 04:05:06', '2000-01-02 04:05:06 UTC'];
        yield 'only leading numeric tokens count' => ['x01 x2000 x1:2:3 02 Jan 2001 4:5:6', '2001-01-02 04:05:06 UTC'];
        yield 'first valid tokens' => ['29 Feb 2000 1:2:3 30 Mar 2024 4:5:6', '2000-02-29 01:02:03 UTC'];

        foreach (['01 Jan 1600 00:00:00', '29 Feb 2001 00:00:00', 'Jan 2001 00:00:00',
            '01 2001 00:00:00', '01 Jan 00:00:00', '01 Jan 2001', '01 Jan 2001 24:00:00',
            '01 Jan 2001 00:60:00', '01 Jan 2001 00:00:60'] as $invalid) {
            yield $invalid => [$invalid, null];
        }
    }

    public function limitsTheWholeFieldAndPreservesQuotedValues(): void
    {
        $uri = new Uri('https://sub.example.org/a/b');
        $value = str_repeat('v', 4092);
        $line = 'a="' . $value . '"';
        Assert::same(StoredCookie::parse($line, $uri, 10)?->value, '"' . $value . '"');
        Assert::null(StoredCookie::parse($line . ' ', $uri, 10));
        $cookie = StoredCookie::parse(' Id = a=b ; DOMAIN = .EXAMPLE.ORG ; Path=relative; SeCuRe; MAX-Age=3', $uri, 10);
        Assert::notNull($cookie);
        Assert::same([$cookie->name, $cookie->value, $cookie->domain, $cookie->path], ['Id', 'a=b', 'example.org', '/a']);
        Assert::true($cookie->secure);
        Assert::false($cookie->hostOnly);
        Assert::same($cookie->expires, 13);
    }

    public function validatesTheNameAndEveryOctetBetweenQuotes(): void
    {
        $uri = new Uri('https://example.org/');
        Assert::same(StoredCookie::parse('id=""', $uri, 10)?->value, '""');

        foreach (['id', 'a b=v', 'id="', 'id="open', 'id=end"', 'id=",a"', 'id="a,"'] as $field) {
            Assert::null(StoredCookie::parse($field, $uri, 10));
        }
        Assert::null(StoredCookie::parse('id=a', new Uri('ftp://example.org'), 10));
        Assert::null(StoredCookie::parse('id=a', new Uri('/path'), 10));
    }

    public function setsHostOnlyAndPathFromTheDestination(): void
    {
        $uri = new Uri('https://sub.example.org/page');
        Assert::same(StoredCookie::parse('id=v', $uri, 10)?->path, '/');
        Assert::same(StoredCookie::parse('id=v; Path=/ab=c', $uri, 10)?->path, '/ab=c');
        Assert::null(StoredCookie::parse('id=v; Domain=other.org', $uri, 10));
        Assert::null(StoredCookie::parse('id=v; Domain=sub.example.org.', $uri, 10));
        Assert::null(StoredCookie::parse('id=v; Domain=example.org.', new Uri('https://example.org./'), 10));
        Assert::null(StoredCookie::parse('id=v; Domain=bad_name.test', new Uri('https://bad_name.test/'), 10));
        Assert::null(StoredCookie::parse('__Host-id=v; Secure; Path=/; Domain=sub.example.org', $uri, 10));
        Assert::null(StoredCookie::parse('__Host-id=v; Path=/', $uri, 10));
        $local = new Uri('http://localhost/');
        Assert::true(StoredCookie::parse('id=v; Domain=localhost', $local, 10)?->hostOnly === true);
        Assert::true(StoredCookie::domainMatches('www.app.example.co.uk', 'app.example.co.uk'));
        Assert::false(StoredCookie::domainMatches('www.app.example.co.uk', 'pp.example.co.uk'));
        Assert::false(StoredCookie::domainMatches('www.app.example.co.uk', 'unrelated.example.co.uk'));
        Assert::false(StoredCookie::domainMatches('127.0.0.1', '0.0.1'));
        Assert::false(StoredCookie::domainMatches('www.app.example.co.uk', ''));
    }

    public function capsMaxAgeAndKeepsTheLastValidExpiry(): void
    {
        $uri = new Uri('https://example.org');
        $expires = 'Expires=01 Jan 1970 00:00:05; Expires=invalid';

        foreach (['' => 5, '; Max-Age=+1' => 5, '; Max-Age=1x' => 5, '; Expires=01 Jan 1970 00:00:09' => 9,
            '; Max-Age=-1' => 10, '; Max-Age=99999999999999999999' => PHP_INT_MAX] as $extra => $expected) {
            Assert::same(StoredCookie::parse("id=v; {$expires}{$extra}", $uri, 10)?->expires, $expected);
        }
    }
}
