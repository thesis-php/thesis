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
     * @param callable(): T $body
     * @return Task<T>
     */
    public function spawn(callable $body): Task;
}
