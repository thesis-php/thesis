<?php

declare(strict_types=1);

namespace Thesis\Io\Reader;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(Bytes::class)]
final class BytesTest
{
    public function readsBytesInChunksAndKeepsTheTotalSize(): void
    {
        $reader = new Bytes("a\0éz");

        Assert::same($reader->read(3), "a\0\xC3");
        Assert::same($reader->size, 5);
        Assert::same($reader->read(PHP_INT_MAX), "\xA9z");
        Assert::null($reader->read(1));
    }

    public function emptyStringIsAlreadyAtEnd(): void
    {
        $reader = new Bytes('');

        Assert::same($reader->size, 0);
        Assert::null($reader->read(1));
    }
}
