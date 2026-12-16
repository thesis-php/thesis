<?php

declare(strict_types=1);

namespace Thesis\Amqp;

use Thesis\Async\Cancelled;

function transactionExceptions(Channel $channel): void
{
    try {
        $channel->transactional(static fn() => throw new \DomainException());
    } catch (\DomainException|AmqpException|Cancelled) {
    } catch (\JsonException) { // @phpstan-ignore catch.neverThrown (Neither the callback nor AMQP throws this.)
    }
}
