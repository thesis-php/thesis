<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Restarts a command when files change, keeping its terminal attached.',
    licenseSince: 2026,
    version: '0.5',
    keywords: ['php', 'hot-reload', 'file-watcher', 'process', 'development', 'unix'],
    require: [
        new Dependency(
            name: 'composer-runtime-api',
            constraint: '^2.2',
            purpose: 'Locates the Composer autoloader from the binary proxy.',
        ),
        new Dependency('ext-pcntl'),
        new Dependency('thesis/async'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/io'),
        new Dependency('thesis/process'),
        new Dependency('thesis/time', '^0.4.1'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    bin: ['bin/hot-reload'],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Tooling, icon: 'refresh-cw'),
);
