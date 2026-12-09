<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\SourceLocation\CallSite;

/**
 * Records task events until stop() or program shutdown.
 *
 * @api
 * @param non-empty-string|null $path base path to which the recorder appends .jsonl and .html
 * @param non-empty-string|null $dir directory for relative trace paths
 * @param bool|null $history keep a timestamped recording for each run
 * @throws \RuntimeException if the recording cannot be opened
 */
function startTracing(?string $path = null, ?string $dir = null, ?bool $history = null): Tracing
{
    return Tracing::open($path, $dir, $history, CallSite::immediate()?->location);
}

/**
 * Records task events while $fn runs.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @param non-empty-string|null $path base path to which the recorder appends .jsonl and .html
 * @param non-empty-string|null $dir directory for relative trace paths
 * @param bool|null $history keep a timestamped recording for each run
 * @return T
 * @throws \RuntimeException if the recording cannot be opened
 */
function trace(callable $fn, ?string $path = null, ?string $dir = null, ?bool $history = null): mixed
{
    $tracing = Tracing::open($path, $dir, $history, CallSite::immediate()?->location);

    try {
        return $fn();
    } finally {
        $tracing->stop();
    }
}
