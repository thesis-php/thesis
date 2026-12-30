<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Kafka client in pure PHP: batching, transactions, group and direct consumers, SASL and TLS.',
    licenseSince: 2026,
    // Above the branch 0.1.x of the older thesis-php/kafka (agents/versions.md).
    version: '0.2',
    title: 'Thesis Kafka',
    keywords: ['php', 'async', 'fibers', 'kafka', 'kafka-client', 'kafka-producer', 'kafka-consumer', 'message-queue', 'transactions'],
    require: [
        // int64 offsets, timestamps and producer ids, uint32 CRC and frame lengths.
        new Dependency('php-64bit'),
        new Dependency('composer-runtime-api', '^2.0'),
        new Dependency('ext-ctype'),
        new Dependency('psr/log', '^3.0'),
        new Dependency('ramsey/uuid', '^4.9'),
        new Dependency('thesis/async'),
        new Dependency('thesis/exceptionally'),
        new Dependency('thesis/io'),
        new Dependency('thesis/net'),
        new Dependency('thesis/suppressed'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('ext-lz4'),
        new Dependency('ext-snappy'),
        new Dependency('ext-zlib'),
        new Dependency('ext-zstd'),
        new Dependency('colinodell/json5', '^3.0'),
        new Dependency('cuyz/valinor', '^2.4'),
        new Dependency('nette/php-generator', '^4.2.1'),
        new Dependency('nikic/php-parser', '^5.7'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/data', '^0.1.3'),
        new Dependency('testo/retry', '^0.1.1'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        // Kafka::tasksLeftAfter() of the test kit observes the tasks of a step.
        new Dependency('thesis/dispatcher'),
        // The logger of examples/.
        new Dependency('thesis/logger'),
        new Dependency('thesis/testo'),
    ],
    suggest: [
        'ext-zlib' => 'For gzip compression',
        'ext-lz4' => 'For LZ4 compression',
        'ext-snappy' => 'For Snappy compression',
        'ext-zstd' => 'For Zstandard compression',
    ],
    optional: ['ext-lz4', 'ext-snappy', 'ext-zlib', 'ext-zstd'],
    // Its tests need the Kafka brokers of compose.yaml, which make infect does not start.
    mutationTesting: false,
);
