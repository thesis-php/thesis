<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

/**
 * @api
 */
interface Middleware
{
    /**
     * @throws \Throwable
     */
    public function handle(Request $request, Next $next): Response;
}
