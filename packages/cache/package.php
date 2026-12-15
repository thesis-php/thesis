<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'A common cache interface for loading values on demand, prefixing keys and disabling caching.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'cache', 'cache-interface'],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'layers'),
);
