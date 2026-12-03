<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX\Internal;

use Testo\Core\Context\TestResult;
use Thesis\TestoPlugin\Internal\SeededVirtualTimeInterceptor;
use function Thesis\AsyncX\randomizeSchedule;
use function Thesis\AsyncX\virtualTime;

/**
 * @internal
 */
final readonly class VirtualTimeInterceptor extends SeededVirtualTimeInterceptor
{
    #[\Override]
    protected static function runOnClock(callable $body, int $seed): TestResult
    {
        return randomizeSchedule(static fn() => virtualTime($body), $seed);
    }
}
