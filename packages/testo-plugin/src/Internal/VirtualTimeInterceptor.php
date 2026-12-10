<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\Internal;

use Testo\Core\Context\TestInfo;
use Testo\Core\Context\TestResult;
use Testo\Pipeline\Attribute\InterceptorOptions;
use Testo\Pipeline\Middleware\TestRunInterceptor;
use function Thesis\Async\virtualTime;

/**
 * @internal
 */
#[InterceptorOptions(order: InterceptorOptions::ORDER_ASYNC_COROUTINE)]
final readonly class VirtualTimeInterceptor implements TestRunInterceptor
{
    public function runTest(TestInfo $info, callable $next): TestResult
    {
        return virtualTime(static fn() => $next($info));
    }
}
