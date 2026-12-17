<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Runs Thesis tasks in the browser with an experimental WebAssembly build of PHP.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'webassembly', 'browser'],
    require: [
        new Dependency('thesis/async'),
        new Dependency('thesis/time'),
    ],
    dist: ['Dockerfile', 'fibers.patch', 'index.html', 'platform.c', 'probe.php', 'worker.js'],
    type: 'project',
);
