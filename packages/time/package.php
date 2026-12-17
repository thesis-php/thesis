<?php

declare(strict_types=1);

use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Dependency;
use Thesis\Monorepo\Documentation;
use Thesis\Monorepo\FixerSkip;
use Thesis\Monorepo\Manifest;
use Thesis\Monorepo\RectorSkip;

return new Manifest(
    description: 'Time\Duration polyfill, duration helpers and PSR-20 clocks.',
    licenseSince: 2026,
    version: '0.4',
    keywords: ['php', 'time', 'duration', 'clock', 'stopwatch', 'psr-20', 'polyfill'],
    require: [
        // PHP 8.2 ships with Debian 12. Before 8.2.2, modify('@...') moved a time by its UTC offset (php-src GH-9891).
        new Dependency(
            name: 'php',
            constraint: '^8.2.2',
            purpose: 'Before PHP 8.2.2, shiftTime() could return a time shifted by its UTC offset.',
        ),
        new Dependency(
            name: 'psr/clock',
            constraint: '^1.0',
            purpose: 'Provides the PSR-20 interface implemented by WallClock and FrozenClock.',
        ),
        new Dependency(
            name: 'symfony/polyfill-php84',
            constraint: '^1.34',
            purpose: 'Provides RoundingMode on PHP versions below 8.4.',
        ),
    ],
    requireDev: [
        new Dependency('ext-pcntl'),
        new Dependency('testo/assert', '^0.1.17'),
        new Dependency('testo/codecov', '^0.2.5'),
        new Dependency('testo/data', '^0.1.10'),
        new Dependency('testo/test', '^0.1.8'),
        new Dependency('testo/testo', '^0.10.60'),
    ],
    skip: [
        new FixerSkip(
            paths: ['polyfill/TimeException.php'],
            reason: 'The polyfill must allow subclasses just like Time\TimeException in PHP 8.6.',
        ),
        new RectorSkip(
            rule: AddTypeToConstRector::class,
            paths: ['src', 'polyfill', 'tests'],
            reason: 'The package runs on PHP 8.2, which has no types of class constants.',
        ),
    ],
    dist: ['polyfill'],
    requireFullMsi: true,
    bit32Testing: true,
    documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'timer'),
);
