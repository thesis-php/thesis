<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'A shared memory cache that coordinates concurrent loads across PHP processes on one host.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis Shared Memory Cache',
    keywords: ['php', 'async', 'cache', 'shared-memory', 'shmop', 'cache-stampede'],
    require: [
        new Dependency('php-64bit', purpose: 'Stores expiry times and load deadlines in integer nanoseconds.'),
        new Dependency('ext-shmop', purpose: 'Reads and writes a shared memory segment.'),
        new Dependency('ext-sysvsem', purpose: 'Protects the cache with System V semaphores.'),
        new Dependency('thesis/async', purpose: 'Suspends callers while another process holds a lock or loads a key.'),
        new Dependency('thesis/cache'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('ext-pcntl'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/lifecycle', '^0.1.9'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency(
            name: 'thesis/cache-local',
            purpose: 'Runs the shared cache contract tests.',
            testFiles: ['tests/helpers.php', 'tests/CacheContract.php'],
        ),
        new Dependency('thesis/io'),
        new Dependency('thesis/process'),
    ],
    rootEntry: true,
    nestedNamespace: true,
    documentation: new Documentation(group: ComponentGroup::Caching, icon: 'graph-hub'),
);
