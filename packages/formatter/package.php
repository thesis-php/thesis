<?php

declare(strict_types=1);

use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;
use Thesis\Monorepo\RectorSkip;

return new Manifest(
    description: 'Formats PHP values and names for error messages.',
    licenseSince: 2026,
    version: '0.2',
    keywords: ['php', 'formatter', 'error-messages'],
    require: [
        new Dependency('php', '^8.4'),
        new Dependency('thesis/source-location'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    skip: [
        new RectorSkip(
            rule: ArrayToFirstClassCallableRector::class,
            paths: ['tests/FormatCodeTest.php'],
            reason: 'The tests format a callable given as an array, a first-class callable is another case.',
        ),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'quote'),
);
