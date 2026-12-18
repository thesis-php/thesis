<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Async\Cancelled;
use Thesis\Async\TaskCancelled;
use Time\TimeException;

function resolutionExceptions(HostResolver $resolver, HostResolver\Dns $dns): void
{
    try {
        $resolver->resolve('db.test');
    } catch (DnsFailed|Cancelled|TaskCancelled|TimeException) {
    } catch (ConnectFailed) { // @phpstan-ignore catch.neverThrown (Resolution precedes the connection.)
    }

    try {
        $dns->resolve('db.test');
    } catch (DnsFailed|Cancelled|TaskCancelled|TimeException) {
    }

    try {
        Socket::connect('db.test', 80, resolver: $dns);
    } catch (ConnectFailed|TlsFailed|Cancelled|TaskCancelled|TimeException) {
    } catch (DnsFailed) { // @phpstan-ignore catch.neverThrown (connect wraps the failure in ConnectFailed.)
    }
}
