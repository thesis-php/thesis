<?php

declare(strict_types=1);

use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\Manifest;
use Thesis\Monorepo\RectorSkip;

return new Manifest(
    description: 'Native structured concurrency for PHP.',
    licenseSince: 2026,
    version: '0.1',
    keywords: [
        'php',
        'async',
        'fibers',
        'event-loop',
        'tracing',
        'streams',
        'signals',
        'timers',
        'channel',
        'deferred',
        'mutex',
        'semaphore',
        'lazy-initialization',
    ],
    require: ['thesis/dispatcher' => '*', 'thesis/source-location' => '*', 'thesis/time' => '^0.4.1'],
    requireDev: [
        'ext-pcntl' => '*',
        'ext-posix' => '*',
        'testo/assert' => '^0.1.17',
        'testo/test' => '^0.1.8',
        'testo/testo' => '^0.10.29',
    ],
    suggest: ['ext-pcntl' => 'To subscribe to Unix signals'],
    optional: ['ext-pcntl'],
    skip: [
        new RectorSkip(
            rule: ClassPropertyAssignToConstructorPromotionRector::class,
            paths: ['src/LocalSemaphore.php'],
            reason: "The property is non-negative-int, the parameter is positive-int: promotion would lose the property's type.",
        ),
    ],
    dist: ['assets'],
    requireFullMsi: true,
    documentation: new Documentation(group: ComponentGroup::Core, icon: 'workflow'),
);
