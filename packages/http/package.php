<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;
use Thesis\TestoPlugin\EventLoopPlugin;

return new Manifest(
    description: 'Asynchronous HTTP/1 client and server with pooling, routing and streamed bodies.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis HTTP',
    keywords: [
        'php',
        'async',
        'http',
        'http1',
        'http-server',
        'http-client',
        'streaming',
        'tls',
        'http-message',
        'http-headers',
        'cookies',
        'router',
        'static-files',
        'query-string',
        'http-trailers',
    ],
    require: [
        // Content-Length and chunk sizes can exceed 2^31.
        'php-64bit' => '*',
        'ext-filter' => '*',
        'league/mime-type-detection' => '^1.16',
        'psr/clock' => '^1.0',
        'psr/log' => '^3.0',
        'thesis/async' => '*',
        'thesis/dispatcher' => '*',
        'thesis/exceptionally' => '*',
        'thesis/net' => '*',
        'thesis/time' => '^0.4.1',
        'thesis/io' => '*',
    ],
    requireDev: [
        'ext-openssl' => '*',
        'ext-zlib' => '*',
        'amphp/http-server' => '^3.4',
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
