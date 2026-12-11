<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Test;
use Thesis\Http\Body\InMemory;

#[Test]
final class InMemoryTest
{
    public function readsInPiecesAndKeepsItsOriginalSizeAndTrailers(): void
    {
        $trailers = new Headers(['x-count' => '1']);
        $body = new InMemory('abc', $trailers);

        Assert::true($body->isBuffered);
        Assert::true($body->mayHaveTrailers);
        Assert::same($body->read(2), 'ab');
        Assert::same($body->read(2), 'c');
        Assert::null($body->read(2));
        Assert::same($body->size, 3);
        Assert::same($body->trailers(), $trailers);
    }

    public function emptyBodyHasNoTrailers(): void
    {
        $body = new InMemory('');

        Assert::same($body->size, 0);
        Assert::null($body->read(1));
        Assert::false($body->mayHaveTrailers);
        Assert::same($body->trailers(), EMPTY_HEADERS);
    }

    public function emptyBodyKeepsSuppliedTrailerLines(): void
    {
        $body = new InMemory('', ['x-final' => ['a', 'b']]);
        Assert::true($body->mayHaveTrailers);
        Assert::null($body->read(1));
        Assert::same($body->trailers()->all('x-final'), ['a', 'b']);
    }
}
