<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'An in-memory LRU cache that protects against cache stampedes within a process.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis Local Cache',
    keywords: ['php', 'async', 'cache', 'lru-cache', 'cache-stampede'],
    require: [
        new Dependency('php-64bit', purpose: 'Stores cache expiry times in integer nanoseconds.'),
        new Dependency('thesis/async', purpose: 'Coordinates concurrent callers loading the same key.'),
        new Dependency('thesis/cache'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/testo-plugin'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    nestedNamespace: true,
    documentation: new Documentation(group: ComponentGroup::Caching, icon: 'memory-stick'),
);
