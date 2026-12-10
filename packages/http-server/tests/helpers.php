<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Thesis\Dispatcher;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Request;
use Uri\Rfc3986\Uri;

function serverContext(): Context
{
    return new Context(new HtmlErrorHandler(), new Dispatcher());
}

function getRequest(string|Uri $uri): Request
{
    return new Request(Method::GET, $uri);
}

/**
 * @param callable(): mixed $fn
 */
function thrown(callable $fn): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $exception) {
        return $exception;
    }

    Assert::fail('Nothing was thrown.');
}

/**
 * Removes the variable timestamp so wire assertions can compare the remaining bytes.
 */
function withoutResponseDate(string $bytes): string
{
    return (string) preg_replace('/(HTTP\/1\.[01] [2-5]\d\d [^\r\n]*)\r\nDate: [^\r\n]+ GMT/', '$1', $bytes);
}
