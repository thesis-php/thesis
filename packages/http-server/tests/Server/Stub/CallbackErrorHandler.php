<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\Server\ErrorHandler;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;

final readonly class CallbackErrorHandler implements ErrorHandler
{
    /**
     * @param \Closure(int<400, 599>, Request): Response $handle
     */
    public function __construct(
        private \Closure $handle,
    ) {}

    public function handleError(int $status, Request $request): Response
    {
        return ($this->handle)($status, $request);
    }
}
