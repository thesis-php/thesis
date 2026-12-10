<?php

declare(strict_types=1);

namespace Thesis\Monorepo;

/**
 * @api
 */
enum ComponentGroup
{
    case Core;
    case Services;
    case Utilities;
    case Tooling;
}
