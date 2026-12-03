<?php

declare(strict_types=1);

use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Thesis\Monorepo\Manifest;
use Thesis\Monorepo\RectorSkip;

return new Manifest(
    description: 'Experimental fiber event loop with tasks, timers, channels, locks and lazy initialization.',
    licenseSince: 2026,
    version: '0.1',
    keywords: [
        'php',
        'async',
        'fibers',
        'event-loop',
        'streams',
        'signals',
        'timers',
        'channel',
        'deferred',
        'mutex',
        'semaphore',
        'lazy-initialization',
    ],
    require: ['thesis/time' => '^0.4.1'],
    suggest: ['ext-pcntl' => 'To subscribe to Unix signals'],
    optional: ['ext-pcntl'],
    skip: [
        new RectorSkip(
            rule: ClassPropertyAssignToConstructorPromotionRector::class,
            paths: ['src/LocalSemaphore.php'],
            reason: "The property is non-negative-int, the parameter is positive-int: promotion would lose the property's type.",
        ),
    ],
);
