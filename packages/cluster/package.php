<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Run a TCP server across worker processes with round robin or port sharing.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'fibers', 'cluster', 'workers', 'tcp', 'round-robin', 'reuseport', 'unix'],
    require: [
        new Dependency('ext-pcntl', purpose: 'Pins workers to individual CPUs on request.'),
        new Dependency('ext-sockets', purpose: 'Passes TCP connections to workers in round-robin order.'),
        new Dependency('thesis/async'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/io'),
        new Dependency('thesis/net'),
        new Dependency('thesis/process'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/http-server'),
        new Dependency('thesis/time'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'server'),
);
