<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
interface Cancel
{
    public function cancel(): void;
}
