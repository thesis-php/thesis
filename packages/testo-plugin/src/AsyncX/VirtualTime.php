<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX;

use Testo\Pipeline\Attribute\FallbackInterceptor;
use Testo\Pipeline\Attribute\Interceptable;
use Thesis\TestoPlugin\AsyncX\Internal\EventLoopInterceptor;

/**
 * Runs the test, its hooks included, on the loop’s virtual clock: see `Thesis\AsyncX\virtualTime()`.
 * On a class, the attribute applies to every test.
 * For a whole suite, see {@see VirtualTimePlugin}.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
#[FallbackInterceptor(EventLoopInterceptor::class)]
final readonly class VirtualTime implements Interceptable
{
    public function __construct(
        public bool $shuffle = true,
    ) {}
}
