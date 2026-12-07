<?php

declare(strict_types=1);

namespace Thesis\Exceptionally\Internal;

/**
 * @internal
 */
final readonly class ErrorHandler
{
    /**
     * @var ?callable(int, string, string, int): mixed
     */
    private mixed $previous;

    public function __construct(
        private int $levels,
    ) {
        $previous = set_error_handler($this);
        // Only the innermost call chooses which levels to throw.
        $this->previous = $previous instanceof self ? $previous->previous : $previous;
    }

    /**
     * @throws \ErrorException
     */
    public function __invoke(int $level, string $message, string $file, int $line): bool
    {
        if ((error_reporting() & $this->levels & $level) !== 0) {
            throw new \ErrorException($message, severity: $level, filename: $file, line: $line);
        }

        return $this->previous !== null && ($this->previous)($level, $message, $file, $line) !== false;
    }
}
