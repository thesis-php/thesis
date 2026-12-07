<?php

declare(strict_types=1);

namespace Thesis\Http;

/**
 * @api
 */
enum SameSite: string
{
    case Lax = 'Lax';
    case Strict = 'Strict';
    case None = 'None';
}
