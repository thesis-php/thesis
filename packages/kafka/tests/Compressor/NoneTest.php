<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Testo\Assert;
use Testo\Test;

#[Test]
final readonly class NoneTest
{
    public function roundTrip(): void
    {
        $in = 'xyz';

        Assert::same(actual: None::Compressor->compress($in), expected: $in);
        Assert::same(actual: None::Compressor->decompress($in), expected: $in);
    }
}
