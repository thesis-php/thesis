<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Pluggable fiber-safe caching with stampede protection.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'cache', 'lru-cache', 'cache-stampede'],
    require: [
        new Dependency('php-64bit', purpose: 'Stores cache expiry times in integer nanoseconds.'),
        new Dependency('thesis/async', purpose: 'Coordinates concurrent callers loading the same key.'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/testo-plugin'),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'layers'),
);
