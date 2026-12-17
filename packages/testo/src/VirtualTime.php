<?php

declare(strict_types=1);

namespace Thesis\Testo;

use Testo\Pipeline\Attribute\FallbackInterceptor;
use Testo\Pipeline\Attribute\Interceptable;
use Thesis\Testo\Internal\VirtualTimeInterceptor;

/**
 * Runs the test and its hooks on the loop’s virtual clock.
 * On a class, the attribute applies to every test.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
#[FallbackInterceptor(VirtualTimeInterceptor::class)]
final readonly class VirtualTime implements Interceptable {}
