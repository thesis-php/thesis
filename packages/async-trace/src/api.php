<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Dispatcher;
use function Thesis\Async\observe;
use function Thesis\exceptionally;

/**
 * Records task events while the callback runs. With no file or THESIS_TRACE_FILE, creates a temporary file.
 *
 * @api
 * @template T
 * @param callable(): T $callback
 * @param non-empty-string|null $file file to create or overwrite
 * @return T
 * @throws \RuntimeException if the recording cannot be opened
 */
function record(callable $callback, ?string $file = null): mixed
{
    if ($file === null) {
        $configured = getenv('THESIS_TRACE_FILE');
        $file = $configured === false || $configured === '' ? null : $configured;
    }

    try {
        $file ??= exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'thesis-trace-'));
        $stream = exceptionally(static fn() => fopen($file, 'w'));
    } catch (\ErrorException $error) {
        throw new \RuntimeException("Cannot open trace recording: {$error->getMessage()}", previous: $error);
    }

    try {
        $path = realpath($file);
        $link = 'https://thesis-php.github.io/thesis/trace/#path=' . rawurlencode($path === false ? $file : $path);
        @file_put_contents('php://stderr', "Trace Studio: {$link}\n");

        return observe(new Dispatcher([new NdjsonWriter($stream)]), $callback);
    } finally {
        @fclose($stream);
    }
}
