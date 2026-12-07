<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Dispatcher;

/**
 * Services shared by every request to the server.
 *
 * @api
 */
final readonly class Context
{
    public function __construct(
        public ErrorHandler $errorHandler,
        public Dispatcher $dispatcher,
    ) {}
}
