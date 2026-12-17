<?php

declare(strict_types=1);

namespace Thesis\Time\Internal;

use Testo\Assert;
use Testo\Test;
use function Thesis\Time\outcome;
use const Thesis\Time\NOT_INT;

#[Test]
final class RoundingTest
{
    // Only 32-bit PHP can reach this boundary through a duration conversion.
    public function roundsAtTheIntegerLimit(): void
    {
        $mode = \RoundingMode::AwayFromZero;
        Assert::same(Rounding::roundQuotient(PHP_INT_MAX, half: null, negative: false, rounding: $mode), PHP_INT_MAX);
        $roundUp = static fn() => Rounding::roundQuotient(PHP_INT_MAX, half: -1, negative: false, rounding: $mode);
        Assert::same(outcome($roundUp), NOT_INT);
    }
}
