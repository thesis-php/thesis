<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Keeps the original exception and any errors raised during cleanup.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'exceptions', 'error-handling', 'suppressed-exceptions'],
    require: [
        new Dependency('php', '^8.3'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'alert-stack'),
);
