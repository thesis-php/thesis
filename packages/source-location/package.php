<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Finds the file and line of a PHP call or declaration.',
    licenseSince: 2026,
    version: '0.2',
    keywords: ['php', 'source-location', 'backtrace', 'debugging'],
    require: [
        new Dependency('php', '^8.4', purpose: 'Uses closure declaration names in stack frames.'),
    ],
    requireDev: [
        new Dependency('composer-runtime-api', '^2.1'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'file-search'),
);
