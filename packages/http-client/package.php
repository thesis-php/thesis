<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Asynchronous HTTP/1.1 client with connection pooling and streamed request and response bodies.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis HTTP Client',
    keywords: ['php', 'async', 'http', 'http1', 'http-client', 'streaming', 'tls', 'redirects', 'gzip', 'cookies'],
    require: [
        'ext-filter' => '*',
        'thesis/async' => '*',
        'thesis/http' => '*',
        'thesis/io' => '*',
        'thesis/net' => '*',
    ],
    requireDev: [
        'ext-openssl' => '*',
        'ext-zlib' => '*',
        'testo/assert' => '^0.1.17',
        'testo/codecov' => '^0.2.5',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
    ],
    rootEntry: true,
    suggest: ['ext-zlib' => 'To decode gzip and deflate responses'],
    dist: ['resources'],
    nestedNamespace: true,
);
