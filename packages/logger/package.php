<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Non-blocking PSR-3 logging with JSON and console output.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'logging', 'psr-3', 'psr-20', 'ndjson', 'console'],
    require: [
        new Dependency('psr/clock', '^1.0'),
        new Dependency('psr/log', '^3.0'),
        new Dependency('thesis/async'),
        new Dependency('thesis/io'),
        new Dependency('thesis/suppressed', purpose: 'Includes secondary failures in exception context.'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency(
            name: 'monolog/monolog',
            constraint: '^3.0',
            purpose: 'Provides the comparison logger for benchmarks.',
        ),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/codecov', '^0.2.5'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'scroll-text'),
);
