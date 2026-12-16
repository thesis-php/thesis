<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Async\Cancelled;
use Thesis\Io\IoException;

function requestExceptions(RequestBody $body): void
{
    try {
        $body->readJson();
    } catch (IoException|Cancelled|\LogicException|\JsonException|\OverflowException) {
    } catch (\UnexpectedValueException) { // @phpstan-ignore catch.neverThrown (Invalid JSON raises JsonException.)
    }
}

function redirectExceptions(string $location): void
{
    try {
        Response::found($location);
    } catch (\ValueError) {
    } catch (IoException) { // @phpstan-ignore catch.neverThrown (Building a redirect does not write it.)
    }
}
