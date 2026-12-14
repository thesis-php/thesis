<?php

declare(strict_types=1);

namespace Thesis\Http\Server\ErrorHandler;

use Thesis\Http\Server\ErrorHandler;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;

/**
 * Formats a status as RFC 9457 Problem Details.
 *
 * @api
 */
final readonly class JsonErrorHandler implements ErrorHandler
{
    public function handleError(int $status, Request $request): Response
    {
        $problem = ['status' => $status];
        $title = Status::reasonPhrase($status);

        if ($title !== null) {
            $problem['title'] = $title;
        }

        return new Response(
            status: $status,
            headers: ['Content-Type' => 'application/problem+json'],
            body: json_encode($problem, JSON_THROW_ON_ERROR),
        );
    }
}
