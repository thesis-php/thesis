<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'An experimental event loop for PHP fibers with awaitable tasks and timers.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'fibers', 'event-loop', 'timers'],
    require: ['thesis/time' => '^0.4.1'],
);
