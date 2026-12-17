<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Retry;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use function Thesis\Kafka\Internal\backoff;
use function Thesis\Time\toSecFloat;

final readonly class OperationTest
{
    /**
     * @param positive-int $attempt
     * @param array{float, float} $range seconds
     */
    #[Test]
    #[DataSet([1, [0.05, 0.10]])]
    #[DataSet([2, [0.10, 0.20]])]
    #[DataSet([3, [0.20, 0.40]])]
    #[DataSet([4, [0.40, 0.80]])]
    #[DataSet([5, [0.50, 1.00]])]
    #[DataSet([6, [0.50, 1.00]])]
    #[DataSet([7, [0.50, 1.00]])]
    public function backoff(int $attempt, array $range): void
    {
        Assert::float(toSecFloat(backoff($attempt)))->between($range[0], $range[1]);
    }
}
