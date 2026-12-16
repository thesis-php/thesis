<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Async\Cancelled;

/**
 * @param Local<string> $cache
 */
function loadingExceptions(Local $cache): void
{
    try {
        $cache->getOrCompute('key', static fn() => throw new \DomainException());
    } catch (\DomainException|Cancelled) {
    } catch (\JsonException) { // @phpstan-ignore catch.neverThrown (No serialization in a local cache.)
    }

    try {
        $cache->getOrCompute('key', static fn() => 'value', static fn() => throw new \DomainException());
    } catch (\DomainException) {
    }
}
