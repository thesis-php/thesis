<?php

declare(strict_types=1);

namespace Thesis\SourceLocation;

/**
 * Where a call is written and which function or method it invokes.
 *
 * @api
 */
final readonly class CallSite
{
    /**
     * Reads a PHP stack frame. Returns null if the frame lacks a source line or a function name.
     *
     * @api
     * @param array{file?: string, line?: int, function?: string, class?: class-string} $frame
     */
    public static function fromFrame(array $frame): ?self
    {
        $file = $frame['file'] ?? '';
        $line = $frame['line'] ?? 0;
        $function = $frame['function'] ?? '';

        if ($function === '' || $file === '' || $line < 1) {
            return null;
        }

        return new self(location: Location::of($file, $line), function: $function, class: $frame['class'] ?? null);
    }

    /**
     * @param non-empty-string $function function name from the stack frame
     * @param ?non-empty-string $class class name from the same frame
     */
    public function __construct(
        public Location $location,
        public string $function,
        public ?string $class,
    ) {}
}
