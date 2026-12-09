<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Http\Headers;
use const Thesis\Http\EMPTY_HEADERS;

#[Test]
final class RequestIdTest
{
    public function allocatesSequentialValuesUnderOnePrefix(): void
    {
        $generator = RequestIdGenerator\Sequential::withRandomPrefix();
        $first = $generator->next(EMPTY_HEADERS);
        Assert::string($first)->matchesRegex('/^[a-f0-9]{16}1$/D');
        Assert::same($generator->next(EMPTY_HEADERS), substr($first, 0, -1) . '2');
    }

    public function appendsTheCounterDirectlyToTheSuppliedPrefix(): void
    {
        $generator = new RequestIdGenerator\Sequential('worker-');
        Assert::same($generator->next(EMPTY_HEADERS), 'worker-1');
        Assert::same($generator->next(EMPTY_HEADERS), 'worker-2');
        Assert::same(new RequestIdGenerator\Sequential('')->next(EMPTY_HEADERS), '1');
    }

    public function acceptsThePrefixLengthInBytes(): void
    {
        $generator = RequestIdGenerator\Sequential::withRandomPrefix(prefixBytes: 3);
        Assert::string($generator->next(EMPTY_HEADERS))->matchesRegex('/^[a-f0-9]{6}1$/D');
    }

    public function acceptsOneHeaderAndPassesTheOriginalHeadersToTheFallback(): void
    {
        $fallback = new RequestIdGenerator\FromHeader(name: 'X-Proxy-Id');
        $generator = new RequestIdGenerator\FromHeader(fallback: $fallback);
        $id = str_repeat('a', 128);
        $headers = new Headers(['x-request-id' => $id, 'X-Proxy-Id' => 'proxy/A:b.c_0-1']);
        Assert::same($generator->next($headers), $id);
        Assert::same($generator->next($headers->with('X-Request-Id', $id . 'a')), 'proxy/A:b.c_0-1');
    }

    /**
     * @param list<string> $lines
     */
    #[DataSet([[]], 'missing')]
    #[DataSet([['']], 'empty')]
    #[DataSet([['abc', 'abc']], 'repeated')]
    #[DataSet([['abc,def']], 'comma list')]
    #[DataSet([['a b']], 'space')]
    #[DataSet([["a\tb"]], 'tab')]
    #[DataSet([['"abc"']], 'quoted')]
    #[DataSet([['café']], 'non-ASCII')]
    public function fallsBackForInvalidRequestIds(array $lines): void
    {
        $generator = new RequestIdGenerator\FromHeader(fallback: new RequestIdGenerator\Sequential('local-'));
        Assert::same($generator->next(new Headers(['X-Request-Id' => $lines])), 'local-1');
    }

    public function onlyCopiesShareTheRequestIdObject(): void
    {
        $first = new Request('test', 'GET', '/');
        $second = new Request('test', 'GET', '/');
        Assert::same((string) $first->id, 'test');
        Assert::notSame($first->id, $second->id);
        Assert::same($first->withBody('payload')->id, $first->id);
    }
}
