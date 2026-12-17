<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Asynchronous HTTP/1 server with routing and streamed bodies.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis HTTP Server',
    keywords: [
        'php',
        'async',
        'http',
        'http1',
        'http-server',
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
        new Dependency('php-64bit', purpose: 'Represents Content-Length and chunk sizes above 2 GiB.'),
        new Dependency('ext-filter', purpose: 'Validates network addresses.'),
        new Dependency(
            name: 'league/mime-type-detection',
            constraint: '^1.16',
            purpose: 'Determines the media type of static files.',
        ),
        new Dependency('psr/clock', '^1.0'),
        new Dependency('psr/log', '^3.0'),
        new Dependency('thesis/async'),
        new Dependency('thesis/dispatcher'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/http'),
        new Dependency('thesis/net'),
        new Dependency('thesis/suppressed', purpose: 'Keeps errors raised while sending an error response.'),
        new Dependency('thesis/time', '^0.4.1'),
        new Dependency('thesis/io'),
    ],
    requireDev: [
        new Dependency('ext-openssl'),
        new Dependency('ext-sockets', purpose: 'Checks TCP resets after response write timeouts.'),
        new Dependency('ext-zlib', purpose: 'Encodes or decodes compressed HTTP bodies.'),
        new Dependency(
            name: 'amphp/http-server',
            constraint: '^3.4',
            purpose: 'Provides the comparison server for benchmarks.',
        ),
        new Dependency('thesis/testo'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/codecov', '^0.2.5'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    nestedNamespace: true,
);
