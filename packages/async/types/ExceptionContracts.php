<?php

declare(strict_types=1);

namespace Thesis\Async;

use Time\Duration;
use Time\TimeException;

function waitExceptions(Duration $duration): void
{
    queue(static fn() => throw new \DomainException());

    try {
        delay($duration);
    } catch (TimeException|Cancelled|\DomainException) {
    }

    queue(static fn() => throw new \DomainException());

    try {
        checkpoint();
    } catch (Cancelled|\DomainException) {
    }

    try {
        onTimer($duration, static fn() => throw new \DomainException());
    } catch (TimeException) {
    } catch (\DomainException) { // @phpstan-ignore catch.neverThrown (Registration does not invoke the callback.)
    }
}

function permitExceptions(Mutex $mutex, KeyedMutex $keyed): void
{
    try {
        $mutex->acquire();
    } catch (Cancelled|Deadlock) {
    }

    try {
        $keyed->acquire('key');
    } catch (Cancelled|Deadlock) {
    }

    try {
        synchronized($mutex, static fn() => null);
    } catch (Cancelled|Deadlock) {
    }

    try {
        synchronizedKey($keyed, 'key', static fn() => null);
    } catch (Cancelled|Deadlock) {
    }
}

function settledExceptions(): void
{
    try {
        allSettled([static fn() => 1]);
    } catch (Cancelled|TaskCancelled|Deadlock) {
    }
}

function serviceExceptions(Service $service, Group $group): void
{
    try {
        $service->start($group);
    } catch (Cancelled|\RuntimeException) {
    }
}
