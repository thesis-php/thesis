<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Router\Internal;

use Thesis\Http\Server\Request;
use Thesis\Http\Server\Router\RouteMatch;

/**
 * @internal
 * @var \WeakMap<Request, RouteMatch>
 */
const ROUTE_MATCHES = new \WeakMap();
