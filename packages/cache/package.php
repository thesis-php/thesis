<?php

declare(strict_types=1);

use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;
use Thesis\TestoPlugin\VirtualTimePlugin;

return new Manifest(
    description: 'Pluggable fiber-safe caching with stampede protection.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'cache', 'lru-cache', 'cache-stampede'],
    require: [
        // LocalCache stores expiry times in integer nanoseconds.
        'php-64bit' => '*',
        'thesis/async' => '*',
        'thesis/time' => '*',
    ],
    requireDev: [
        'testo/assert' => '^0.1.17',
        'testo/data' => '^0.1.10',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
        'thesis/testo-plugin' => '*',
    ],
    testoPlugins: [new VirtualTimePlugin()],
    requireFullMsi: true,
    documentation: new Documentation(icon: 'layers'),
);
