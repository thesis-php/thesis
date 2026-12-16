<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Async\Cancelled;
use Thesis\Io\IoException;

function responseExceptions(ResponseBody $body): void
{
    try {
        $body->readBytes();
    } catch (IoException|Cancelled|\LogicException|\OverflowException) {
    } catch (\JsonException) { // @phpstan-ignore catch.neverThrown (Only readJson decodes the body.)
    }

    try {
        $body->readJson();
    } catch (IoException|Cancelled|\LogicException|\JsonException|\OverflowException) {
    }
}
