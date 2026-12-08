<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use function Thesis\SourceLocation\callSite;

/**
 * Records task events until stop() or program shutdown.
 *
 * @api
 * @param non-empty-string|null $file file to create or overwrite
 * @throws \RuntimeException if the recording cannot be opened
 */
function startTracing(?string $file = null): Recording
{
    return Recording::open($file, callSite()?->location);
}

/**
 * Records task events while $fn runs. With no file or THESIS_TRACE_FILE, creates a file under ./var/traces/.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @param non-empty-string|null $file file to create or overwrite
 * @return T
 * @throws \RuntimeException if the recording cannot be opened
 */
function trace(callable $fn, ?string $file = null): mixed
{
    $recording = Recording::open($file, callSite()?->location);

    try {
        return $fn();
    } finally {
        $recording->stop();
    }
}
