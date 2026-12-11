<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'A small HTTP server with console logging that shows how concurrent requests overlap.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'demo', 'http', 'http-server', 'https', 'logging'],
    require: [
        new Dependency('ext-pcntl'),
        new Dependency('thesis/async'),
        new Dependency('thesis/dispatcher'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/http-server', purpose: 'Serves the demo routes and static files.'),
        new Dependency('thesis/io', purpose: 'Writes log output to standard error.'),
        new Dependency('thesis/logger', purpose: 'Writes the demo server logs to the console.'),
        new Dependency('thesis/net', purpose: 'Configures listening addresses and TLS certificates.'),
        new Dependency('thesis/time', purpose: 'Parses the delay requested by the wait route.'),
    ],
    requireDev: [
        new Dependency('thesis/async-trace', purpose: 'Records traces of demo requests.'),
        new Dependency('thesis/hot-reload', purpose: 'Restarts the demo when source files change.'),
    ],
    dist: ['app.php', 'public', 'tls'],
    type: 'project',
    devMain: true,
);
