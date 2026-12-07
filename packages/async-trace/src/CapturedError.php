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
    public function __construct(
        public readonly string $class,
        string $message,
        string $file,
        int $line,
    ) {
        if ($class === '') {
            throw new \InvalidArgumentException('Expected a recorded exception class.');
        }

        parent::__construct($message);
        $this->file = $file;
        $this->line = $line;
    }
}
