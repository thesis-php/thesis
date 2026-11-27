<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * @api
 *
 * @template-covariant T = mixed
 */
interface Task
{
    /**
     * @return T
     */
    public function await(): mixed;
}
