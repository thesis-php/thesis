<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\FixerSkip;
use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Turns PHP errors into exceptions.',
    licenseSince: 2026,
    version: '0.5',
    keywords: ['php', 'error-handling', 'exceptions', 'warnings'],
    require: [
        new Dependency('php', '^8.2'),
    ],
    requireDev: [
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.29'),
    ],
    rootEntry: true,
    skip: [
        new FixerSkip(
            paths: ['tests/Exceptionally/helpers.php'],
            reason: 'error_suppression puts @ before trigger_error() of E_USER_DEPRECATED, the tests need it unsuppressed.',
        ),
    ],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'shield-exclamation-point'),
);
