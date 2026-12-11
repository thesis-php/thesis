<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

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
        new Dependency('php-64bit', purpose: 'Represents Content-Length and chunk sizes above 2 GiB.'),
        new Dependency('ext-filter', purpose: 'Validates cookie domains.'),
        new Dependency('thesis/async'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/time', '^0.4.1'),
        new Dependency('thesis/io'),
    ],
    requireDev: [
        new Dependency('ext-zlib', purpose: 'Encodes or decodes compressed HTTP bodies.'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/codecov', '^0.2.5'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    suggest: ['ext-zlib' => 'To encode and decode gzip and deflate bodies'],
    optional: ['ext-zlib'],
    requireFullMsi: true,
);
