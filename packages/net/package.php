<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Non-blocking TCP, UDP and Unix sockets for PHP.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'fibers', 'networking', 'sockets', 'tcp', 'udp', 'unix-socket', 'tls', 'dns'],
    require: [
        new Dependency('php-64bit', purpose: 'Represents the full unsigned 32-bit DNS record TTL.'),
        new Dependency('ext-filter', purpose: 'Validates network addresses.'),
        new Dependency('ext-openssl'),
        new Dependency('thesis/async'),
        new Dependency('thesis/io'),
        new Dependency('thesis/time'),
    ],
    requireDev: [
        new Dependency('ext-intl', purpose: 'Converts internationalized DNS names to ASCII.'),
        new Dependency('ext-sockets', purpose: 'Passes TCP sockets between processes and reads connection errors.'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/testo-plugin'),
    ],
    suggest: [
        'ext-intl' => 'To resolve internationalized host names (Пример.test)',
        'ext-sockets' => 'To pass TCP sockets between processes with SocketChannel and report connection errors',
    ],
    optional: ['ext-intl', 'ext-sockets'],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Core, icon: 'network'),
);
