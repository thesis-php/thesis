<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'A cache contract for async PHP with on-demand loading and configurable TTLs.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'cache', 'cache-interface', 'serialization'],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Caching, icon: 'layers'),
);
