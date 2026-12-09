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
     * Called before request events. An exception aborts the exchange before the handler runs.
     *
     * @return non-empty-string
     */
    public function next(Headers $headers): string;
}
