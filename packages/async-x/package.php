<?php

declare(strict_types=1);

use Thesis\Monorepo\Manifest;

return new Manifest(
    description: 'Experimental PHP fiber event loop with awaitable tasks, timers and shared lazy initialization.',
    licenseSince: 2026,
    version: '0.1',
    keywords: ['php', 'async', 'fibers', 'event-loop', 'timers', 'lazy-initialization'],
    require: ['thesis/time' => '^0.4.1'],
);
