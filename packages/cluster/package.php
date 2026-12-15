<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'TCP load balancing with round robin, least connections or port sharing.',
    licenseSince: 2026,
    version: '0.1',
    keywords: [
        'php', 'async', 'fibers', 'cluster', 'workers', 'tcp', 'load-balancing',
        'round-robin', 'least-connections', 'reuseport', 'unix',
    ],
    require: [
        new Dependency('ext-pcntl', purpose: 'Pins workers to individual CPUs on request.'),
        new Dependency('ext-sockets', purpose: 'Passes TCP sockets to workers for round robin and least connections.'),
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
