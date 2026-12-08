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

    private function __construct(
        private int $levels,
        private bool $reportedOnly,
    ) {
        $previous = set_error_handler($this);
        // Only the innermost call chooses which levels to throw.
        $this->previous = $previous instanceof self ? $previous->previous : $previous;
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return (T is false ? never : T)
     * @throws \ErrorException
     */
    public static function run(callable $fn, int $levels, bool $reportedOnly): mixed
    {
        new self($levels, $reportedOnly);

        try {
            $result = $fn();
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            // E_WARNING: it stands for the warning that a function of PHP fails with
            throw new \ErrorException('The function returned false and no error was thrown', severity: E_WARNING);
        }

        return $result;
    }

    /**
     * @throws \ErrorException
     */
    public function __invoke(int $level, string $message, string $file, int $line): bool
    {
        if (($this->levels & $level) !== 0 && (!$this->reportedOnly || (error_reporting() & $level) !== 0)) {
            throw new \ErrorException($message, severity: $level, filename: $file, line: $line);
        }

        return $this->previous !== null && ($this->previous)($level, $message, $file, $line) !== false;
    }
}
