<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use function Thesis\Http\Internal\isToken;
use function Thesis\Http\Internal\quote;

/**
 * Sets the request ID on responses returned by the next handler.
 *
 * @api
 */
final readonly class AddRequestIdToResponse implements Middleware
{
    /**
     * @param non-empty-string $name
     * @throws \ValueError if the header name is invalid
     */
    public function __construct(
        private string $name = 'X-Request-Id',
    ) {
        if (!isToken($name)) {
            throw new \ValueError(\sprintf('A header name must be a token, got %s.', quote($name)));
        }
    }

    /**
     * @throws \ValueError if the request ID cannot be sent unchanged in a header
     * @throws \Throwable if generating the ID or calling the downstream pipeline fails
     */
    public function handle(Request $request, Context $context, Pipeline $pipeline): Response
    {
        $response = $pipeline->proceed();
        $id = $request->id;

        if (trim($id, " \t") !== $id) {
            throw new \ValueError('A request ID sent in a header cannot start or end with a space or tab.');
        }

        return $response->withHeader($this->name, $id);
    }
}
