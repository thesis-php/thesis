<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Asynchronous HTTP/1.1 client with connection pooling and streamed request and response bodies.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis HTTP Client',
    keywords: ['php', 'async', 'http', 'http1', 'http-client', 'streaming', 'tls', 'redirects', 'gzip', 'cookies'],
    require: [
        new Dependency('ext-filter', purpose: 'Validates cookie domains and IP addresses.'),
        new Dependency('thesis/async'),
        new Dependency('thesis/http'),
        new Dependency('thesis/io'),
        new Dependency('thesis/net'),
    ],
    requireDev: [
        new Dependency('ext-openssl'),
        new Dependency('ext-zlib', purpose: 'Encodes or decodes compressed HTTP bodies.'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/codecov', '^0.2.5'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    suggest: ['ext-zlib' => 'To decode gzip and deflate responses'],
    dist: ['resources'],
    requireFullMsi: true,
    nestedNamespace: true,
);
