<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

/**
 * @api
 */
interface ErrorHandler
{
    /**
     * Returns a response with the supplied status.
     *
     * @param int<400, 599> $status
     */
    public function handleError(int $status, Request $request): Response;
}
