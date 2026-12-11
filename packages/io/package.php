<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Binary buffers and non-blocking streams for PHP.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis IO',
    keywords: ['php', 'async', 'fibers', 'io', 'non-blocking-io', 'streams', 'buffer', 'binary', 'string-reader'],
    require: [
        new Dependency('php-64bit', purpose: 'Reads and writes 64-bit integers in binary buffers.'),
        new Dependency('thesis/async'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/codecov', '^0.2.5'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/lifecycle', '^0.1.9'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Core, icon: 'binary'),
);
