<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * @api
 */
interface Group
{
    /**
     * @template T
     * @param callable(self): T $body
     * @return Task<T>
     */
    public function task(callable $body): Task;
}
