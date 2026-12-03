<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX\Internal;

use Testo\Core\Context\TestInfo;
use Testo\Core\Context\TestResult;
use Testo\Pipeline\Attribute\Interceptable;
use Testo\Pipeline\Attribute\InterceptorOptions;
use Testo\Pipeline\Middleware\TestRunInterceptor;
use Testo\Pipeline\Policy\ConflictPolicy;
use Thesis\TestoPlugin\AsyncX\EventLoop;
use Thesis\TestoPlugin\AsyncX\VirtualTime;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\virtualTime;

/**
 * The loop owns the fiber of the test, so it is inner to the guards of Testo that keep the state of a test
 * (its assertions, messages, error handlers, coverage): outer to them, it would run the tasks of the test
 * while they have stepped aside. Still outer to the lifecycle hooks, which run right before the test:
 * they can wait too.
 *
 * Testo adds attribute interceptors after the suite default. The last one selects the clock.
 *
 * @internal
 */
#[InterceptorOptions(order: InterceptorOptions::ORDER_ASYNC_COROUTINE, onConflict: ConflictPolicy::Last)]
final readonly class EventLoopInterceptor implements TestRunInterceptor
{
    /**
     * @param EventLoop|VirtualTime $mode
     */
    public function __construct(
        private Interceptable $mode,
        private VirtualTimeInterceptor $seeded,
    ) {}

    #[\Override]
    public function runTest(TestInfo $info, callable $next): TestResult
    {
        if ($this->mode instanceof VirtualTime) {
            if ($this->mode->shuffle) {
                return $this->seeded->runTest($info, $next);
            }

            /** @var TestResult */
            return virtualTime(static fn(): mixed => $next($info));
        }

        /** @var TestResult */
        return async(static fn(): mixed => $next($info));
    }
}
