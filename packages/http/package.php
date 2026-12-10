<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;
use Thesis\TestoPlugin\EventLoopPlugin;

return new Manifest(
    description: 'Shared HTTP headers, cookies, streamed bodies and HTTP/1 framing.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis HTTP',
    keywords: [
        'php',
        'async',
        'http',
        'http1',
        'streaming',
        'http-message',
        'http-headers',
        'cookies',
        'http-trailers',
    ],
    require: [
        // Content-Length and chunk sizes can exceed 2^31.
        'php-64bit' => '*',
        'ext-filter' => '*',
        'thesis/async' => '*',
        'thesis/exceptionally' => '*',
        'thesis/time' => '^0.4.1',
        'thesis/io' => '*',
    ],
    requireDev: [
        'ext-zlib' => '*',
        'thesis/testo-plugin' => '*',
        'testo/assert' => '^0.1.17',
        'testo/codecov' => '^0.2.5',
        'testo/data' => '^0.1.10',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
    ],
    suggest: ['ext-zlib' => 'To encode and decode gzip and deflate bodies'],
    optional: ['ext-zlib'],
    testoPlugins: [new EventLoopPlugin()],
);
