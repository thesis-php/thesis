<?php

declare(strict_types=1);

namespace Thesis\Http\Server\ErrorHandler;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Router;
use Thesis\Http\Status;
use function Thesis\Http\getRequest;
use function Thesis\Http\Server\Internal\collectBody;

#[Test]
#[Covers(JsonErrorHandler::class)]
final class JsonErrorHandlerTest
{
    public function returnsProblemDetailsForAMissingRoute(): void
    {
        $context = new Context(new JsonErrorHandler(), new Dispatcher());
        $response = new Router([])(getRequest('/missing'), $context);

        Assert::same($response->status, Status::NOT_FOUND);
        Assert::same($response->headers->get('Content-Type'), 'application/problem+json');
        Assert::same(json_decode(collectBody($response->takeBody()), associative: true, flags: JSON_THROW_ON_ERROR), ['status' => 404, 'title' => 'Not Found']);
    }

    public function omitsTheTitleForAnUnknownStatus(): void
    {
        $response = new JsonErrorHandler()->handleError(599, getRequest('/'));

        Assert::same($response->status, 599);
        Assert::same(json_decode(collectBody($response->takeBody()), associative: true, flags: JSON_THROW_ON_ERROR), ['status' => 599]);
    }
}
