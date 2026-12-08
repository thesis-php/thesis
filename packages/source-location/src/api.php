<?php

declare(strict_types=1);

namespace Thesis\SourceLocation;

/**
 * Where the current function or method was called. Null when the call has no source line.
 *
 * @api
 */
function callSite(): ?CallSite
{
    $frame = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? null;

    return $frame === null ? null : CallSite::fromFrame($frame);
}

/**
 * Finds the nearest call written outside the given directories. Null if none is found within $limit frames.
 * Pass the source directories of the libraries whose internal calls should be skipped.
 *
 * @api
 * @param non-empty-list<non-empty-string> $directories directories, with or without a trailing separator
 * @param positive-int $limit frames to look through, the call of callSiteOutside() included
 */
function callSiteOutside(array $directories, int $limit = 20): ?CallSite
{
    $prefixes = [];

    foreach ($directories as $directory) {
        $resolved = str_contains($directory, "\0") ? false : @realpath($directory);
        $prefixes[] = rtrim($resolved === false ? $directory : $resolved, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
    }

    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit) as $frame) {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($frame['file'] ?? '', $prefix)) {
                continue 2;
            }
        }

        $site = CallSite::fromFrame($frame);

        if ($site !== null) {
            return $site;
        }
    }

    return null;
}
