<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Virtual time and randomized scheduling for Testo.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'testing', 'testo', 'event-loop', 'virtual-time'],
    require: [
        'internal/container' => '^1.1',
        'testo/testo' => '^0.10.39',
        'thesis/async' => '*',
    ],
    requireDev: [
        'internal/path' => '^1.3',
        'testo/assert' => '^0.1.17',
        'testo/test' => '^0.1.8',
        'thesis/time' => '*',
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Tooling, icon: 'testo'),
);
