<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Renders Twig templates as buffered or streamed HTTP responses.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'http', 'http-server', 'html', 'twig', 'templates', 'streaming', 'mime-types'],
    require: [
        new Dependency(
            name: 'league/mime-type-detection',
            constraint: '^1.16',
            purpose: 'Looks up the media type by template extension.',
        ),
        new Dependency('thesis/async'),
        new Dependency('thesis/http'),
        new Dependency('thesis/http-server'),
        new Dependency('twig/twig', '^3.18'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
        new Dependency('thesis/io'),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Services, icon: 'twig'),
);
