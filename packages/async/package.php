<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Native structured concurrency for PHP.',
    licenseSince: 2026,
    version: '0.1',
    keywords: [
        'php',
        'async',
        'fibers',
        'event-loop',
        'tracing',
        'streams',
        'signals',
        'timers',
        'channel',
        'deferred',
        'mutex',
        'semaphore',
        'lazy-initialization',
    ],
    require: [
        new Dependency('thesis/dispatcher'),
        new Dependency('thesis/source-location', purpose: 'Records where tasks were created and suspended.'),
        new Dependency('thesis/suppressed', purpose: 'Keeps additional task failures with the primary exception.'),
        new Dependency(
            name: 'thesis/time',
            constraint: '^0.4.1',
            purpose: 'Measures elapsed time and schedules timers.',
        ),
    ],
    requireDev: [
        new Dependency('ext-pcntl'),
        new Dependency('ext-posix', purpose: 'Sends process signals in tests.'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    suggest: ['ext-pcntl' => 'To subscribe to Unix signals'],
    optional: ['ext-pcntl'],
    dist: ['assets'],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Core, icon: 'cpu'),
);
