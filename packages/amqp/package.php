<?php

declare(strict_types=1);

use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'AMQP 0.9.1 client for RabbitMQ: publisher confirms, consumers as iterators, reconnects.',
    licenseSince: 2026,
    version: '2.0',
    title: 'Thesis AMQP',
    keywords: ['php', 'async', 'fibers', 'amqp', 'amqp-client', 'rabbitmq', 'message-queue'],
    require: [
        new Dependency('php-64bit', purpose: 'Represents AMQP frame sizes, body sizes and delivery tags.'),
        new Dependency('ext-filter', purpose: 'Validates integer connection options.'),
        new Dependency('ext-uri', purpose: 'Parses AMQP connection URIs.'),
        new Dependency('thesis/async'),
        new Dependency('thesis/io', purpose: 'Reads and writes AMQP frames.'),
        new Dependency('thesis/net', purpose: 'Connects to the broker over TCP or TLS.'),
        new Dependency('thesis/suppressed', purpose: 'Attaches rollback failures to the callback exception.'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('ext-simplexml', purpose: 'Reads the AMQP XML specification during code generation.'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/testo'),
    ],
    // The test of the protocol layer compares the files in src/ with what generate() gives
    devFiles: ['codegen/generate.php'],
    // Its tests need RabbitMQ, which make infect does not start, and its mutants have not been collected yet.
    mutationTesting: false,
);
