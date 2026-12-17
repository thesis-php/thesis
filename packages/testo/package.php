<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Virtual time and randomized task scheduling for Testo.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'testing', 'testo', 'event-loop', 'virtual-time'],
    require: [
        new Dependency(
            name: 'internal/container',
            constraint: '^1.1',
            purpose: 'Registers test interceptors with the Testo container.',
        ),
        new Dependency('testo/testo', '^0.10.39'),
        new Dependency('thesis/async'),
    ],
    requireDev: [
        new Dependency('internal/path', '^1.3'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('thesis/time'),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Tooling, icon: 'testo'),
);
