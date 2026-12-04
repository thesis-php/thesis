<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'A small HTTP server with console logging that shows how concurrent requests overlap.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'demo', 'http', 'http-server', 'https', 'logging'],
    require: [
        'ext-pcntl' => '*',
        'thesis/async' => '*',
        'thesis/dispatcher' => '*',
        'thesis/exceptionally' => '*',
        'thesis/http' => '*',
        'thesis/io' => '*',
        'thesis/logger' => '*',
        'thesis/net' => '*',
        'thesis/time' => '*',
    ],
    requireDev: [
        'thesis/async-trace' => '*',
        'thesis/hot-reload' => '*',
    ],
    dist: ['app.php', 'index.html', 'tls'],
    type: 'project',
    devMain: true,
);
