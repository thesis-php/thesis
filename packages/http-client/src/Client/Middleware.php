<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Http\Client\Middleware\Pipeline;

/**
 * @api
 */
interface Middleware
{
    /**
     * The caller receives failures from this middleware and the downstream pipeline.
     */
    public function handle(Request $request, Pipeline $pipeline): Response;
}
