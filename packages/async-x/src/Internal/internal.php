<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
function loop(): Loop
{
    /** @var Loop */
    static $loop = new Loop();

    return $loop;
}
