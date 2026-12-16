<?php

declare(strict_types=1);

namespace Thesis\Amqp;

use Thesis\Async\Cancelled;
use Thesis\Async\TaskCancelled;
use Time\TimeException;

function startupExceptions(Client $client): void
{
    try {
        $client->channel();
    } catch (AmqpException|Cancelled|TaskCancelled|TimeException|\ValueError|\LogicException) {
    } catch (\JsonException) { // @phpstan-ignore catch.neverThrown (The handshake does not decode JSON.)
    }
}
