<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;
use Thesis\TestoPlugin\EventLoopPlugin;

return new Manifest(
    description: 'Fast binary I/O: typed byte buffer, non-blocking streams, stdio and a string reader.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis IO',
    keywords: ['php', 'async', 'fibers', 'io', 'non-blocking-io', 'streams', 'buffer', 'binary', 'string-reader'],
    require: [
        // int64 and uint64 of Buffer are a native int (pack('J')), uint32 fits in int only on 64-bit.
        'php-64bit' => '*',
        'thesis/async' => '*',
        'thesis/time' => '*',
    ],
    requireDev: [
        'testo/assert' => '^0.1.17',
        'testo/codecov' => '^0.2.5',
        'testo/data' => '^0.1.10',
        'testo/lifecycle' => '^0.1.9',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
        'thesis/testo-plugin' => '*',
    ],
    testoPlugins: [new EventLoopPlugin()],
    requireFullMsi: true,
);
