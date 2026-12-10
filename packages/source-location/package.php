<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Locates call sites and declarations.',
    licenseSince: 2026,
    version: '0.2',
    keywords: ['php', 'source-location', 'backtrace', 'debugging'],
    require: [
        // Since PHP 8.4 a closure frame names its declaration.
        'php' => '^8.4',
    ],
    requireDev: [
        'composer-runtime-api' => '^2.1',
        'testo/assert' => '^0.1.17',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'file-search'),
);
