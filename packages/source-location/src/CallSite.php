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
     * Where the current function or method was called. Null when the call has no source line.
     *
     * @api
     */
    public static function immediate(): ?self
    {
        // A third frame costs more to collect and leaves frame 1 unchanged.
        $frame = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, /* @infection-ignore IncrementInteger */ 2)[1] ?? null;

        return $frame === null ? null : self::fromFrame($frame);
    }

    /**
     * Finds the nearest call written outside the given directories. Null if none is found within $limit frames.
     * Pass the source directories of the libraries whose internal calls should be skipped.
     *
     * @api
     * @param non-empty-list<non-empty-string> $directories directories, with or without a trailing separator
     * @param positive-int $limit frames to look through, the call of outside() included
     */
    public static function outside(array $directories, int $limit = 20): ?self
    {
        $prefixes = [];

        foreach ($directories as $directory) {
            $resolved = str_contains($directory, "\0") ? false : @realpath($directory);
            $path = $resolved === false ? $directory : $resolved;
            $prefixes[] = rtrim($path, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit) as $frame) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($frame['file'] ?? '', $prefix)) {
                    continue 2;
                }
            }

            $site = self::fromFrame($frame);

            if ($site !== null) {
                return $site;
            }
        }

        return null;
    }

    /**
     * Reads a PHP stack frame. Returns null if the frame lacks a source line or a function name.
     *
     * @api
     * @param array{file?: string, line?: int, function?: string, class?: class-string} $frame
     */
    public static function fromFrame(array $frame): ?self
    {
        $file = $frame['file'] ?? '';
        $function = $frame['function'] ?? '';

        if ($function === '' || $file === '' || !isset($frame['line']) || $frame['line'] < 1) {
            return null;
        }

        return new self(location: Location::of($file, $frame['line']), function: $function, class: $frame['class'] ?? null);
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
