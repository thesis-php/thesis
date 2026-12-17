<?php

declare(strict_types=1);

use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;
use Thesis\Monorepo\RectorSkip;

return new Manifest(
    description: 'Helps PHPStan infer more precise types for Thesis code.',
    licenseSince: 2026,
    version: '0.1',
    title: 'Thesis PHPStan',
    keywords: ['php', 'phpstan', 'phpstan-extension', 'static-analysis'],
    require: [
        new Dependency('phpstan/phpstan', '^2.3'),
    ],
    requireDev: [
        new Dependency('thesis/async'),
        new Dependency('thesis/time'),
    ],
    skip: [
        new RectorSkip(
            rule: StringClassNameToClassConstantRector::class,
            paths: ['src'],
            reason: 'A class of a package is recognized by its name: the extension does not require the packages it knows.',
        ),
    ],
    dist: ['extension.neon'],
    type: 'phpstan-extension',
    // phpstan/extension-installer includes the configs of an installed package of type phpstan-extension
    extra: ['phpstan' => ['includes' => ['extension.neon']]],
    documentation: new Documentation(group: ComponentGroup::Tooling, icon: 'phpstan'),
);
