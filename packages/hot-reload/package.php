<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Restarts a command on file changes, preserving its TTY.',
    licenseSince: 2026,
    version: '0.5',
    keywords: ['php', 'hot-reload', 'file-watcher', 'process', 'development', 'unix'],
    require: [
        'composer-runtime-api' => '^2.2', // The vendor-bin proxy supplies $_composer_autoload_path.
        'ext-pcntl' => '*',
        'thesis/async' => '*',
        'thesis/exceptionally' => '*',
        'thesis/io' => '*',
        'thesis/process' => '*',
        'thesis/time' => '^0.4.1',
    ],
    requireDev: [
        'testo/assert' => '^0.1.17',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
    ],
    bin: ['bin/hot-reload'],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Tooling, icon: 'refresh-cw'),
);
