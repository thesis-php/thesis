<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use const Thesis\AsyncX\Internal\TASKS;

/**
 * The loop has a pending wait and no work, timer or stream that can complete it.
 *
 * @api
 */
final class Deadlock extends \LogicException
{
    /**
     * @internal
     */
    public static function inLoop(): self
    {
        $places = [self::waitLocation(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))];

        foreach (TASKS as $fiber => $_) {
            if ($fiber->isSuspended()) {
                /** @var list<array{file?: string, line?: int}> $trace */
                $trace = new \ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS);
                $places[] = self::waitLocation($trace);
            }
        }

        return new self(implode("\n", ['The loop has no work that can complete the wait.', ...$places]));
    }

    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param array<array{file?: string, line?: int}> $trace
     */
    private static function waitLocation(array $trace): string
    {
        foreach ($trace as $frame) {
            if (isset($frame['file'], $frame['line']) && !str_starts_with($frame['file'], __DIR__ . '/')) {
                return $frame['file'] . ':' . $frame['line'];
            }
        }

        return 'Unknown suspension location';
    }
}
