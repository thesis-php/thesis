<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

/**
 * Sent to a dispatcher when its last observe() call ends.
 *
 * @api
 */
final readonly class ObserverDetached {}
