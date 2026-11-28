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
     * @throws Cancelled if the group and the calling task were cancelled
     * @throws TaskCancelled if the group is still finishing after cancellation and the caller is active
     * @throws \LogicException if the group has finished
     */
    public function task(callable $body): Task;
}
