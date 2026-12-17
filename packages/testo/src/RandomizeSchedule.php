<?php

declare(strict_types=1);

namespace Thesis\Testo;

use Testo\Pipeline\Attribute\FallbackInterceptor;
use Testo\Pipeline\Attribute\Interceptable;
use Thesis\Testo\Internal\RandomizeScheduleInterceptor;

/**
 * Shuffles ready work on the loop while the test and its hooks run.
 * On a class, the attribute applies to every test.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
#[FallbackInterceptor(RandomizeScheduleInterceptor::class)]
final readonly class RandomizeSchedule implements Interceptable {}
