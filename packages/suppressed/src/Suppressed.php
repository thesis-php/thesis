<?php

declare(strict_types=1);

namespace Thesis;

/**
 * @api
 */
final class Suppressed
{
    /**
     * @var \WeakMap<\Throwable, array<int, \Throwable>>
     */
    private static \WeakMap $errors;

    private function __construct() {}

    /**
     * Attaches another failure to $error. Ignores duplicate objects and $error itself.
     */
    public static function add(\Throwable $error, \Throwable $suppressed): void
    {
        if ($error === $suppressed) {
            return;
        }

        self::$errors ??= new \WeakMap();
        self::$errors[$error] ??= [];
        self::$errors[$error][spl_object_id($suppressed)] = $suppressed;
    }

    /**
     * Returns $next if $primary is null. Otherwise attaches $next to $primary and returns $primary.
     */
    public static function combine(?\Throwable $primary, \Throwable $next): \Throwable
    {
        if ($primary === null) {
            return $next;
        }

        self::add($primary, $next);

        return $primary;
    }

    /**
     * @return list<\Throwable> failures attached directly to $error, in order of first addition
     */
    public static function all(\Throwable $error): array
    {
        return array_values(self::$errors[$error] ?? []);
    }
}
