<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'A simple, non-blocking PSR-3 logger with JSON output.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'logging', 'psr-3', 'psr-20', 'ndjson', 'console'],
    require: [
        'psr/clock' => '^1.0',
        'psr/log' => '^3.0',
        'thesis/async' => '*',
        'thesis/io' => '*',
        'thesis/time' => '*',
    ],
    requireDev: [
        'monolog/monolog' => '^3.0',
        'testo/assert' => '^0.1.17',
        'testo/codecov' => '^0.2.5',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
    ],
    rootEntry: true,
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'scroll-text'),
);
