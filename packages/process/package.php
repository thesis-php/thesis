<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Group-owned Unix worker processes with signal handling and inherited IPC descriptors.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'fibers', 'process', 'subprocess', 'workers', 'ipc', 'unix'],
    require: [
        new Dependency('ext-pcntl'),
        new Dependency('thesis/async'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/io'),
    ],
    requireDev: [
        new Dependency(
            name: 'amphp/process',
            constraint: '^2.1',
            purpose: 'Provides a reference implementation for process benchmarks.',
        ),
        new Dependency(
            name: 'symfony/process',
            constraint: '^8.1',
            purpose: 'Provides a reference implementation for process benchmarks.',
        ),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/time'),
    ],
    rootEntry: true,
);
