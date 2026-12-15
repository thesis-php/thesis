<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Router\Internal;

use Thesis\Http\Method;
use Thesis\Http\Server\Router\MethodNotAllowed;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Router\RouteMatch;

/**
 * @internal
 */
final class RouteNode
{
    /**
     * @var array<string, self>
     */
    public array $literals = [];

    /**
     * @var array<string, array{RouteSegment, self}>
     */
    public array $expressions = [];

    public bool $isLiteralOnly = true;

    public ?self $parameter = null;

    public ?self $remainder = null;

    /**
     * @var array<string, self>
     */
    public array $remainderExpressions = [];

    public ?self $optional = null;

    /**
     * @var array<array-key, array{Route, list<non-empty-string>}|RouteMatch>
     */
    private array $routes = [];

    /**
     * @var array{Route, list<non-empty-string>}|null
     */
    private ?array $fallback = null;

    /**
     * @param list<non-empty-string> $names
     */
    public function register(Route $route, array $names): void
    {
        if ($route->methods === null) {
            if ($this->fallback !== null) {
                throw new \ValueError("Duplicate fallback route {$route->pattern}.");
            }
            $this->fallback = [$route, $names];

            return;
        }

        foreach ($route->methods as $method) {
            if (isset($this->routes[$method])) {
                throw new \ValueError("Duplicate route {$method} {$route->pattern}.");
            }
            $this->routes[$method] = $names === []
                ? new RouteMatch($route, $method, $route->defaults)
                : [$route, $names];
        }
    }

    /**
     * @param list<string> $segments
     * @param list<string> $values
     */
    public function find(array $segments, int $offset, array $values, string $method): null|RouteMatch|MethodNotAllowed
    {
        $node = $this;

        while (($segment = $segments[$offset] ?? null) !== null) {
            ++$offset;

            if ($node->isLiteralOnly) {
                $child = $node->literals[$segment] ?? null;

                if ($child === null) {
                    return null;
                }
                $node = $child;

                continue;
            }
            $literal = $node->literals[$segment] ?? null;
            $hasRemainder = $node->remainder !== null || $node->remainderExpressions !== [];

            if ($literal !== null) {
                // A stricter condition only uses the recursive lookup for more literal children.
                if (!$hasRemainder && (/* @infection-ignore LogicalOr */ $segment === ''
                    || ($node->parameter === null && $node->expressions === []))
                ) {
                    $node = $literal;

                    continue;
                }
                $match = $literal->find($segments, $offset, $values, $method);

                if ($match !== null) {
                    return $match;
                }
            }

            if ($segment !== '') {
                foreach ($node->expressions as [$expression, $child]) {
                    $captures = $expression->match($segment);

                    if ($captures !== null) {
                        $match = $child->find($segments, $offset, [...$values, ...$captures], $method);

                        if ($match !== null) {
                            return $match;
                        }
                    }
                }

                if ($node->parameter !== null) {
                    if (!$hasRemainder) {
                        $values[] = $segment;
                        $node = $node->parameter;

                        continue;
                    }
                    $match = $node->parameter->find($segments, $offset, [...$values, $segment], $method);

                    if ($match !== null) {
                        return $match;
                    }
                }
            }

            if (!$hasRemainder) {
                // Without any remainder routes, matchRemainder() also returns null.
                // @infection-ignore ReturnRemoval
                return null;
            }

            return $node->matchRemainder(implode('/', \array_slice($segments, $offset - 1)), $values, $method);
        }

        if ($node->routes !== [] || $node->fallback !== null) {
            return $node->select($values, $method);
        }

        return $node->optional?->select($values, $method) ?? $node->matchRemainder('', $values, $method);
    }

    /**
     * @param list<string> $values
     */
    private function matchRemainder(string $tail, array $values, string $method): null|RouteMatch|MethodNotAllowed
    {
        $node = $this->remainder;

        foreach ($this->remainderExpressions as $regex => $candidate) {
            if ($tail === '' && $candidate->optional === null) {
                continue;
            }
            $result = preg_match($regex, $tail);

            if ($result === false) {
                throw new \RuntimeException(preg_last_error_msg());
            }

            if ($result === 1) {
                $node = $candidate;
                break;
            }
        }

        if ($tail === '') {
            $node = $node?->optional;
        }

        return $node?->select([...$values, $tail], $method);
    }

    /**
     * @param list<string> $values
     */
    public function select(array $values, string $method): RouteMatch|MethodNotAllowed
    {
        if ($method === Method::HEAD && !isset($this->routes[$method]) && isset($this->routes[Method::GET])) {
            $method = Method::GET;
        }
        $entry = $this->routes[$method] ?? $this->fallback;

        if ($entry === null) {
            $methods = array_keys($this->routes);

            if (isset($this->routes[Method::GET]) && !isset($this->routes[Method::HEAD])) {
                $methods[] = Method::HEAD;
            }

            /** @var non-empty-list<string> */
            $allowedMethods = array_map(strval(...), $methods);

            return new MethodNotAllowed($allowedMethods);
        }

        if ($entry instanceof RouteMatch) {
            return $entry;
        }
        [$route, $names] = $entry;
        $params = array_combine($names, $values);

        if ($route->defaults !== []) {
            $params += $route->defaults;
        }

        return new RouteMatch($route, $method, $params);
    }
}
