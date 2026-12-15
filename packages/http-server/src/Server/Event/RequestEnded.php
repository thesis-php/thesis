<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Event;

use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Time\Duration;

/**
 * @api
 */
final readonly class RequestEnded
{
    public function __construct(
        public Request $request,
        public ?int $status,
        public bool $isResponseWritten,
        public Duration $duration,
        public ?Response $response = null,
    ) {}
}
