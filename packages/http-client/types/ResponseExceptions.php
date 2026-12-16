<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Async\Cancelled;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\IoException;

function responseExceptions(Response $response): void
{
    try {
        $response->readBytes();
    } catch (IoException|Cancelled|ConcurrentRead) {
    } catch (\JsonException) { // @phpstan-ignore catch.neverThrown (Only readJson decodes the body.)
    }

    try {
        $response->readJson();
    } catch (IoException|Cancelled|ConcurrentRead|\JsonException|\OverflowException) {
    }
}
