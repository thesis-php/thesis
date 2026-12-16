<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\SourceLocation\CallSite;

/**
 * Records task events until stop() or program shutdown.
 *
 * @api
 * @param non-empty-string|null $path output base path, or a directory ending in / to mirror the entry script
 * @param bool|null $history keep a timestamped recording for each run
 * @param string|null $mount host[:local], with the current directory used when local is omitted or empty
 * @throws \ValueError if the mount is invalid
 * @throws \RuntimeException if the recording cannot be opened
 */
function startTracing(?string $path = null, ?bool $history = null, ?string $mount = null): Tracing
{
    return Tracing::open($path, $history, $mount, CallSite::immediate()?->location);
}

/**
 * Records task events while $fn runs.
 * If $fn throws, the exception reaches the caller after recording stops.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @param non-empty-string|null $path output base path, or a directory ending in / to mirror the entry script
 * @param bool|null $history keep a timestamped recording for each run
 * @param string|null $mount host[:local], with the current directory used when local is omitted or empty
 * @return T
 * @throws \ValueError if the mount is invalid
 * @throws \RuntimeException if the recording cannot be opened
 */
function trace(callable $fn, ?string $path = null, ?bool $history = null, ?string $mount = null): mixed
{
    $tracing = Tracing::open($path, $history, $mount, CallSite::immediate()?->location);

    try {
        return $fn();
    } finally {
        $tracing->stop();
    }
}
