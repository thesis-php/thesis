<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * @api
 *
 * @template-covariant T = mixed
 */
interface Awaitable
{
    /**
     * @return T
     * @throws \Throwable if the awaited operation failed
     * @throws Cancelled if the caller is cancelled outside a shield, even when the result is already available
     */
    public function await(): mixed;
}
