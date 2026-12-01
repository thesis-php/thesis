<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX\Internal;

use Testo\Core\Context\TestResult;
use Testo\Pipeline\Attribute\InterceptorOptions;
use Testo\Pipeline\Policy\ConflictPolicy;
use Thesis\TestoPlugin\Internal\SeededVirtualTimeInterceptor;
use function Thesis\AsyncX\virtualTime;

/**
 * Outer to the lifecycle hooks, which run right before the test, and inner to data providers:
 * the hooks share the test's clock, and every data set starts at zero. Inner to the guards of Testo too,
 * see {@see EventLoopInterceptor}.
 *
 * Each test uses its own seed to order fibers that are ready together, unless it uses the seed from
 * `THESIS_SEED`. A failing test prints its seed so you can replay the order.
 *
 * One per test: registered by the plugin and by the attribute alike, it is the same class, which conflicts with itself.
 *
 * @internal
 */
#[InterceptorOptions(order: InterceptorOptions::ORDER_ASYNC_COROUTINE, onConflict: ConflictPolicy::First)]
final readonly class VirtualTimeInterceptor extends SeededVirtualTimeInterceptor
{
    #[\Override]
    protected static function runOnClock(callable $body, int $seed): TestResult
    {
        return virtualTime($body, $seed);
    }
}
