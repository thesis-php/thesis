<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Router;

use Thesis\Http\Server\ContextKey;

/**
 * The route selected for the handler.
 *
 * @api
 * @var ContextKey<?RouteMatch>
 */
const ROUTE_MATCH = new ContextKey(null);
