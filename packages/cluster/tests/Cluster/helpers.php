<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Testo\Assert;
use Thesis\Async\StreamWatcher;
use Thesis\Io\Stream;

function assertUnbufferedControl(Stream $control): void
{
    // Buffered waits still deliver every byte. Check the mode without timing the event loop.
    $watcher = new \ReflectionProperty(Stream::class, 'watcher')->getValue($control);
    \assert($watcher instanceof StreamWatcher);
    Assert::same(new \ReflectionProperty(StreamWatcher::class, 'unbuffered')->getValue($watcher), true);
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
