<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Test;
use Thesis\Http\Server\Middleware\AddRequestIdToResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use function Thesis\Http\serverContext;

#[Test]
final class AddRequestIdToResponseTest
{
    public function replacesExistingValuesWithTheAssignedRequestId(): void
    {
        $handler = Pipeline::wrap(
            handler: static fn() => new Response(404, ['x-request-id' => ['old', 'duplicate']], 'missing'),
            middleware: [new AddRequestIdToResponse()],
        );
        $request = new Request('local-1', 'GET', '/', ['X-Request-Id' => 'unaccepted']);
        $response = $handler($request, serverContext());

        Assert::same($response->headers->all('X-Request-Id'), ['local-1']);
        Assert::same($response->status, 404);
        Assert::same($response->takeBody()->readAll(), 'missing');
    }

    public function canSetACustomHeader(): void
    {
        $handler = Pipeline::wrap(static fn() => new Response(), [new AddRequestIdToResponse('X-Correlation-Id')]);
        $response = $handler(new Request('proxy-42', 'GET', '/'), serverContext());

        Assert::same($response->headers->all('X-Correlation-Id'), ['proxy-42']);
        Assert::false($response->headers->has('X-Request-Id'));
    }
}
