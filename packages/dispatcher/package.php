<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Dispatches events based on listener parameter types.',
    licenseSince: 2026,
    version: '0.4',
    keywords: ['php', 'event-dispatcher', 'events'],
    require: [
        new Dependency('php', '^8.4'),
        new Dependency('thesis/formatter', purpose: 'Formats listener signatures in diagnostic messages.'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'radio-tower'),
);
