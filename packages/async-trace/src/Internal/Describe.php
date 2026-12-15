<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Trace\CapturedError;
use function Thesis\Formatter\formatValue;

/**
 * The task label shared by writers and reports: `task 'fetch' at /app/src/main.php:12`.
 *
 * @internal
 */
final readonly class Describe
{
    public static function errorClass(\Throwable $error): string
    {
        return $error instanceof CapturedError ? $error->class : $error::class;
    }

    /**
     * @return non-empty-string
     */
    public static function scope(TaskCreated $event): string
    {
        $label = self::label($event);

        return $event->location === null ? $label : $label . ' at ' . $event->location;
    }

    /**
     * @return non-empty-string
     */
    public static function label(TaskCreated $event): string
    {
        $label = $event->isDaemon ? 'daemon' : 'task';

        if ($event->label !== null) {
            $label .= ' ' . formatValue($event->label);
        }

        if ($event->limit !== null) {
            $label .= ' (timeout ' . Seconds::format($event->limit) . 's)';
        }

        return $label;
    }
}
