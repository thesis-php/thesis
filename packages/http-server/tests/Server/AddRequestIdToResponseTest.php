<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Server\Middleware\AddRequestIdToResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use function Thesis\Http\Server\Internal\collectBody;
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
        $request = new Request(
            method: 'GET',
            uri: '/',
            headers: ['X-Request-Id' => 'unaccepted'],
            id: new RequestIdGenerator\Sequential(first: 42),
        );
        $response = $handler($request, serverContext());

        Assert::same($response->headers->all('X-Request-Id'), ['42']);
        Assert::same($response->status, 404);
        Assert::same(collectBody($response->takeBody()), 'missing');
    }

    public function rejectsAnIdThatTheHeaderWouldTrim(): void
    {
        $handler = Pipeline::wrap(static fn() => new Response(), [new AddRequestIdToResponse()]);
        $request = new Request('GET', '/', id: " local-42\t");

        Expect::exception(\ValueError::class);
        $handler($request, serverContext());
    }

    public function canSetACustomHeader(): void
    {
        $handler = Pipeline::wrap(static fn() => new Response(), [new AddRequestIdToResponse('X-Correlation-Id')]);
        $response = $handler(new Request('GET', '/', ['X-Request-Id' => 'proxy-42']), serverContext());

        Assert::same($response->headers->all('X-Correlation-Id'), ['proxy-42']);
        Assert::false($response->headers->has('X-Request-Id'));
    }
}
