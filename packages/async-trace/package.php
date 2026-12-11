<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Trace thesis/async tasks to diagnose cancellation, blocking code and long waits.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'fibers', 'tracing', 'jsonl', 'debugging', 'cancellation', 'blocking', 'watchdog'],
    require: [
        new Dependency('php-64bit', purpose: 'Stores trace timestamps and durations in integer nanoseconds.'),
        new Dependency('psr/clock', '^1.0'),
        new Dependency('thesis/async'),
        new Dependency('thesis/dispatcher', purpose: 'Subscribes to task lifecycle events.'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/formatter', '^0.2.2'),
        new Dependency('thesis/source-location'),
        new Dependency('thesis/time', '^0.4.3'),
    ],
    requireDev: [
        new Dependency(
            name: 'justinrainbow/json-schema',
            constraint: '^6.15.1',
            purpose: 'Validates trace output against its JSON schema.',
        ),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/testo-plugin'),
    ],
    dist: ['resources'],
    nestedNamespace: true,
);
