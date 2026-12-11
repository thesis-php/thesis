<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

/**
 * The exception details saved by the recorder.
 *
 * @api
 */
final class CapturedError extends \RuntimeException
{
    /**
     * @param non-empty-string $class
     */
    public function __construct(
        public readonly string $class,
        string $message,
        string $file,
        int $line,
    ) {
        parent::__construct($message);
        $this->file = $file;
        $this->line = $line;
    }
}
