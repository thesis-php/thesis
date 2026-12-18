<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Headers;

#[Test]
final readonly class RequestIdTest
{
    public function usesTheSuppliedId(): void
    {
        $request = new Request('GET', '/', ['X-Request-Id' => 'upstream'], id: 'local');
        Assert::same('local', $request->id);
    }

    public function generatesOnFirstReadAndCachesTheResult(): void
    {
        $generator = new RequestIdGenerator\Sequential(first: 0);
        $first = new Request('GET', '/', id: $generator);
        $second = new Request('GET', '/', id: $generator);

        Assert::same(['0', '1', '0'], [$second->id, $first->id, $second->id]);
    }

    public function startsAtTheLargestInteger(): void
    {
        $generator = new RequestIdGenerator\Sequential(first: PHP_INT_MAX);
        $headers = new Headers();
        Assert::same((string) PHP_INT_MAX, $generator->next($headers));

        Expect::exception(\TypeError::class);
        $generator->next($headers);
    }

    public function usesTheConfiguredPrefixLengthAndSeparator(): void
    {
        $generator = new RequestIdGenerator\WithRandomPrefix(
            generator: new RequestIdGenerator\Sequential(),
            bytes: 3,
            separator: '_',
        );
        $headers = new Headers();
        $first = $generator->next($headers);
        Assert::same(1, preg_match('/^[0-9a-f]{6}_1$/D', $first));
        Assert::same(substr($first, 0, 6) . '_2', $generator->next($headers));
    }

    public function countsOnlyGeneratedIds(): void
    {
        $generator = new RequestIdGenerator\FromHeader();
        $first = new Request('GET', '/', id: $generator);
        Assert::same(1, preg_match('/^[0-9a-f]{32}-1$/D', $first->id));
        $prefix = substr($first->id, 0, 32);

        foreach (['0', str_repeat('Ab0._-', 21) . 'XY'] as $id) {
            $request = new Request('GET', '/', ['X-Request-ID' => $id], id: $generator);
            Assert::same($id, $request->id);
        }

        foreach (['', ['a', 'a'], 'a,b', 'a b', "a\tb", 'é', str_repeat('x', 129)] as $index => $value) {
            $request = new Request('GET', '/', ['x-request-id' => $value], id: $generator);
            Assert::same($prefix . '-' . ($index + 2), $request->id);
        }
    }
}
