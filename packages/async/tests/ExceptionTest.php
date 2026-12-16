<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Time\sec;

#[Test]
final class ExceptionTest
{
    public function callersCanSimulateOutcomesWithoutCancellingATask(): void
    {
        $limit = sec(5);
        $timeout = new TimedOut($limit);
        Assert::same($timeout->timeout, $limit);
        Assert::null($timeout->getPrevious());
        Assert::null(new TaskCancelled()->getPrevious());
        Assert::null(new OnceCancelled()->getPrevious());
    }
}
