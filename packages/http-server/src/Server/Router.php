<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Async\Cancelled;
use Thesis\Http\Method;
use Thesis\Http\Server\Router\Internal\RouteNode;
use Thesis\Http\Server\Router\Internal\RouteSegment;
use Thesis\Http\Server\Router\MethodNotAllowed;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Router\RouteFailure;
use Thesis\Http\Server\Router\RouteMatch;
use Thesis\Http\Status;
use Thesis\Io\IoException;
use function Thesis\Http\Internal\isToken;
use function Thesis\Http\Server\Internal\decodeRequestPath;
use const Thesis\Http\Server\Router\ROUTE_MATCH;

/**
 * @api
 */
final class Router
{
    /**
     * @var list<Route> original routes in registration order
     */
    public readonly array $list;

    private readonly RouteNode $root;

    /**
     * @var array<string, array<array-key, RouteMatch>>
     */
    private array $exact = [];

    /**
     * @var array<string, Route>
     */
    private array $exactFallback = [];

    /**
     * @var array<string, RouteNode> literal prefixes ending in an ordinary parameter
     */
    private array $trailing = [];

    /**
     * @param iterable<Route> $routes
     * @throws \ValueError for duplicate routes, invalid patterns or methods
     */
    public function __construct(iterable $routes)
    {
        $this->root = new RouteNode();
        $registered = [];

        foreach ($routes as $route) {
            $this->register($route);
            $registered[] = $route;
        }
        $this->list = $registered;

        foreach ($this->exact as &$methods) {
            if (isset($methods[Method::GET])) {
                $methods[Method::HEAD] ??= $methods[Method::GET];
            }
        }

        foreach ($this->trailing as $prefix => $parent) {
            // Each candidate has a parameter. Discarding the index leaves the tree lookup available.
            // @infection-ignore Identical, LogicalOrAllSubExprNegation
            if ($parent->literals !== [] || $parent->expressions !== [] || $parent->parameter === null) {
                unset($this->trailing[$prefix]);
            } else {
                $this->trailing[$prefix] = $parent->parameter;
            }
        }
    }

    public function match(Request $request): RouteMatch|RouteFailure|MethodNotAllowed
    {
        $path = $request->uri->getRawPath();

        if ($path === '') {
            if (
                $request->uri->getScheme() === null
                || $request->method === Method::CONNECT
                || ($request->method === Method::OPTIONS && $request->uri->getRawQuery() === null)
            ) {
                return RouteFailure::NotFound;
            }
            $path = '/';
        }

        $path = decodeRequestPath($path);

        if ($path === null) {
            return RouteFailure::BadPath;
        }

        if (isset($this->exact[$path])) {
            $routes = $this->exact[$path];

            if (isset($routes[$request->method])) {
                return $routes[$request->method];
            }

            if (isset($this->exactFallback[$path])) {
                $route = $this->exactFallback[$path];

                return new RouteMatch($route, $request->method);
            }

            /** @var non-empty-list<string> */
            $methods = array_map(strval(...), array_keys($routes));

            return new MethodNotAllowed($methods);
        }

        if ($path[0] !== '/') {
            return RouteFailure::NotFound;
        }

        // The prefix index only saves a tree lookup.
        if (/* @infection-ignore NotIdentical */ $this->trailing !== []) {
            $slash = strrpos($path, '/');
            \assert($slash !== false);

            // A longer prefix ends inside the final segment, so the tree handles that match.
            // @infection-ignore IncrementInteger
            $offset = $slash + 1;
            // A matching prefix ends at the last slash, with a nonempty segment still to read.
            // @infection-ignore DecrementInteger, IncrementInteger, UnwrapSubstr
            $node = $this->trailing[substr($path, 0, $offset)] ?? null;

            if ($node !== null && $offset < \strlen($path)) {
                // The tree selects the same final parameter.
                // @infection-ignore ReturnRemoval
                return $node->select([substr($path, $offset)], $request->method);
            }
        }

        if ($path === '/') {
            // An empty segment list reaches the endpoint at any offset.
            // @infection-ignore DecrementInteger, IncrementInteger
            return ($this->root->literals[''] ?? null)?->find([], 0, [], $request->method)
                ?? $this->root->find([], 0, [], $request->method)
                ?? RouteFailure::NotFound;
        }

        return $this->root->find(explode('/', $path), 1, [], $request->method) ?? RouteFailure::NotFound;
    }

    /**
     * @throws IoException if draining the request body fails
     * @throws Cancelled if cancellation interrupts dispatch
     * @throws \Throwable if a route handler, error handler or event listener throws
     */
    public function __invoke(Request $request, Context $context): Response
    {
        $match = $this->match($request);

        if ($match instanceof MethodNotAllowed) {
            $methods = $match->allowedMethods;

            if (!\in_array(Method::OPTIONS, $methods, true)) {
                $methods[] = Method::OPTIONS;
            }
            $allow = implode(', ', $methods);

            if ($request->method === Method::OPTIONS) {
                if (!$request->body->isClaimed) {
                    $request->body->drain();
                }

                return new Response(headers: ['Allow' => $allow]);
            }
            $response = $context->errorHandler->handleError(Status::METHOD_NOT_ALLOWED, $request);

            return $response->withHeader('Allow', $allow);
        }

        if ($match === RouteFailure::NotFound) {
            $emptyPath = $request->uri->getRawPath() === '';

            if ($emptyPath && $request->method === Method::OPTIONS && $request->uri->getRawQuery() === null) {
                return new Response(Status::NO_CONTENT);
            }

            $status = $emptyPath && $request->method === Method::CONNECT ? Status::NOT_IMPLEMENTED : Status::NOT_FOUND;

            return $context->errorHandler->handleError($status, $request);
        }

        if ($match === RouteFailure::BadPath) {
            return $context->errorHandler->handleError($match->value, $request);
        }

        if ($context->dispatcher->listens(Event\RouteMatched::class)) {
            $context->dispatcher->dispatch(new Event\RouteMatched(
                request: $request,
                match: $match,
            ));
        }

        return ($match->route->handler)($request, $context->with(ROUTE_MATCH, $match));
    }

    private function register(Route $route): void
    {
        $pattern = $route->pattern;

        if (!str_starts_with($pattern, '/') || str_contains($pattern, "\0")) {
            throw new \ValueError("Invalid route pattern '{$pattern}'.");
        }

        foreach ($route->methods ?? [] as $method) {
            if (!isToken($method)) {
                throw new \ValueError("Invalid HTTP method '{$method}'.");
            }
        }

        $optionalSlash = str_ends_with($pattern, '[/]');
        $path = $optionalSlash ? substr($pattern, 0, -3) : $pattern;

        if (strpbrk($path, '{}') === false && $route->requirements === [] && $route->defaults === []) {
            foreach ($optionalSlash ? [$path, $path . '/'] : [$path] as $literal) {
                if ($route->methods === null) {
                    if (isset($this->exactFallback[$literal])) {
                        throw new \ValueError("Duplicate fallback route {$pattern}.");
                    }
                    $this->exact[$literal] ??= [];
                    $this->exactFallback[$literal] = $route;

                    continue;
                }

                foreach ($route->methods as $method) {
                    if (isset($this->exact[$literal][$method])) {
                        throw new \ValueError("Duplicate route {$method} {$pattern}.");
                    }
                    $this->exact[$literal][$method] = new RouteMatch($route, $method);
                }
            }

            // The exact table handles these paths before the tree can use a duplicate entry.
            // @infection-ignore ReturnRemoval
            return;
        }
        $segments = $path === '/' ? [] : explode('/', substr($path, 1));
        $node = $this->root;
        $names = [];
        $optional = false;

        foreach ($segments as $index => $segment) {
            preg_match_all(
                '/\{([A-Za-z_][A-Za-z_0-9]*)([?+*]?)\}/',
                $segment,
                $tokens,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
            );
            $literals = [];
            $requirements = [];
            $end = 0;
            $modifier = '';
            $before = $names;

            foreach ($tokens as [[$token, $start], [$name], [$suffix]]) {
                $modifier = $suffix;

                if (\in_array($name, $names, true) || ($modifier !== '' && $segment !== $token)) {
                    throw new \ValueError("Invalid parameter '{$segment}' in '{$pattern}'.");
                }
                $names[] = $name;
                $literal = substr($segment, $end, $start - $end);
                $literals[] = self::literal($literal, $segment, $pattern);
                $requirements[] = $route->requirements[$name] ?? null;
                $end = $start + \strlen($token);
            }
            $literals[] = self::literal(substr($segment, $end), $segment, $pattern);

            if ($optional && $modifier !== '?') {
                throw new \ValueError("Optional parameters must be trailing in '{$pattern}'.");
            }

            if ($modifier === '?') {
                $optional = true;

                if ($optionalSlash) {
                    $slash = $node->literals[''] ??= new RouteNode();
                    ($slash->optional ??= new RouteNode())->register($route, $before);
                }
                ($node->optional ??= new RouteNode())->register($route, $before);
            }

            if ($tokens !== []) {
                $node->isLiteralOnly = false;
            }

            if ($tokens === []) {
                $node = $node->literals[$segment] ??= new RouteNode();
            } elseif ($modifier === '+' || $modifier === '*') {
                if ($optionalSlash || $index !== array_key_last($segments)) {
                    throw new \ValueError("Invalid remainder in '{$pattern}'.");
                }

                if (isset($requirements[0])) {
                    $regex = RouteSegment::requirement($requirements[0], $pattern);
                    $node = $node->remainderExpressions[$regex] ??= new RouteNode();
                } else {
                    $node = $node->remainder ??= new RouteNode();
                }

                if ($modifier === '*') {
                    ($node->optional ??= new RouteNode())->register($route, $names);
                }
            } elseif ($segment === $tokens[0][0][0] && !isset($route->requirements[$tokens[0][1][0]])) {
                if ($before === [] && $index === array_key_last($segments)) {
                    // A negative start or the full pattern cannot create a key used by the prefix lookup.
                    // @infection-ignore DecrementInteger, UnwrapSubstr
                    $this->trailing[substr($path, 0, -\strlen($segment))] = $node;
                }
                $node = $node->parameter ??= new RouteNode();
            } else {
                $key = serialize([$literals, $requirements]);
                $node->expressions[$key] ??= [new RouteSegment($literals, $requirements, $pattern), new RouteNode()];
                $node = $node->expressions[$key][1];
            }
        }

        if (array_diff(array_keys($route->requirements + $route->defaults), $names) !== []) {
            throw new \ValueError("Unknown parameter in '{$pattern}'.");
        }
        $node->register($route, $names);

        if ($optionalSlash) {
            ($node->literals[''] ??= new RouteNode())->register($route, $names);
        }
    }

    private static function literal(string $literal, string $segment, string $pattern): string
    {
        if (strpbrk($literal, '{}') !== false) {
            throw new \ValueError("Invalid parameter '{$segment}' in '{$pattern}'.");
        }

        return $literal;
    }
}
