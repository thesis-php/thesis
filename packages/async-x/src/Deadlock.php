<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Loop;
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
     * @param ?\Fiber<*, *, *, *> $root
     */
    public static function inLoop(Loop $loop, ?\Fiber $root): self
    {
        $places = [];

        if ($root?->isSuspended() === true) {
            $places[] = self::waitLocation($root);
        }

        foreach (TASKS as $fiber => $task) {
            if ($task->belongsTo($loop) && $fiber->isSuspended()) {
                $places[] = self::waitLocation($fiber);
            }
        }

        return new self(implode("\n", ['The loop has no work that can complete the wait.', ...$places]));
    }

    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param \Fiber<*, *, *, *> $fiber
     */
    private static function waitLocation(\Fiber $fiber): string
    {
        /** @var list<array{file?: string, line?: int}> $trace */
        $trace = new \ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS);

        foreach ($trace as $frame) {
            if (isset($frame['file'], $frame['line']) && !str_starts_with($frame['file'], __DIR__ . '/')) {
                return $frame['file'] . ':' . $frame['line'];
            }
        }

        return 'Unknown suspension location';
    }
}
