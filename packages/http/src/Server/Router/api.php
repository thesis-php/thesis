<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Router;

use Thesis\Http\Server\Attribute;
use Thesis\Http\Server\Request;

/**
 * @api
 * @var Attribute<RouteMatch>
 */
const ROUTE_MATCH = new Attribute();

/**
 * Returns the decoded parameter, or null if the request has no match or the parameter is absent.
 *
 * @api
 */
function routeParam(Request $request, string $name): ?string
{
    return $request->attribute(ROUTE_MATCH)?->param($name);
}
