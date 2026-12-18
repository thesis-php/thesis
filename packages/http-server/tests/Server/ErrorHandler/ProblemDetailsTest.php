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
use function Thesis\Http\Internal\collectBody;

#[Test]
#[Covers(ProblemDetails::class)]
final class ProblemDetailsTest
{
    public function returnsProblemDetailsForAMissingRoute(): void
    {
        $context = new Context(new ProblemDetails(), new Dispatcher());
        $response = new Router([])(getRequest('/missing'), $context);

        Assert::same($response->status, Status::NOT_FOUND);
        Assert::same($response->headers->get('Content-Type'), 'application/problem+json');
        $problem = json_decode(collectBody($response->takeBody()), associative: true, flags: JSON_THROW_ON_ERROR);
        Assert::same($problem, ['status' => 404, 'title' => 'Not Found']);
    }

    public function omitsTheTitleForAnUnknownStatus(): void
    {
        $response = new ProblemDetails()->handleError(599, getRequest('/'));

        Assert::same($response->status, 599);
        $problem = json_decode(collectBody($response->takeBody()), associative: true, flags: JSON_THROW_ON_ERROR);
        Assert::same($problem, ['status' => 599]);
    }
}
