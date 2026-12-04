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
        $viewer = \dirname(__DIR__) . '/resources/trace.html';
        $link = 'file://' . str_replace('%2F', '/', rawurlencode($viewer)) . '#path=' . rawurlencode($recording->path);

        @file_put_contents('php://stderr', <<<TEXT
            Trace Studio: {$link}
            Recording: {$recording->path}

            TEXT);

        return observe(new Dispatcher([new NdjsonWriter($recording->stream)]), $fn);
    } finally {
        $recording->close();
    }
}
