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
     * @throws \Throwable
     */
    public function handle(Request $request, Pipeline $pipeline): Response;
}
