<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\Headers;

/**
 * @api
 */
interface RequestIdGenerator
{
    /**
     * Called on first access to the request ID. Implementations must return without suspending.
     *
     * @return non-empty-string
     */
    public function next(Headers $headers): string;
}
