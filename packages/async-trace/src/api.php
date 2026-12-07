<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Dispatcher;
use function Thesis\Async\observe;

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
    $recording = Internal\RecordingFile::open($file);

    try {
        return observe(new Dispatcher([new JsonWriter($recording->stream)]), $fn);
    } finally {
        $recording->finish();
    }
}
