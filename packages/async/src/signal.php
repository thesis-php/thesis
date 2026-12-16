<?php

declare(strict_types=1);

namespace Thesis\Async;

use const Thesis\Async\Internal\LOOP;

/**
 * Registers a callback in the current loop. It runs between fibers and must not suspend.
 * Multiple subscriptions to the same closure and signal call it once per delivery.
 * Call the returned closure in the subscribing loop to remove this subscription. Repeated calls are harmless.
 *
 * @api
 * @param positive-int $signal
 * @param \Closure(int): void $handler
 * @param-later-invoked-callable $handler
 * @return \Closure(): void
 * @throws \LogicException without ext-pcntl
 * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
 */
function onSignal(int $signal, \Closure $handler): \Closure
{
    if (!\function_exists('pcntl_signal')) {
        throw new \LogicException('Signals need ext-pcntl.');
    }

    $id = LOOP->watchSignal($signal, $handler);

    return static function () use ($id) {
        LOOP->cancel($id);
    };
}

/**
 * Subscribes before calling $fn and releases every subscription when $fn returns or throws.
 * Iteration waits for the next signal number and can throw Cancelled while waiting.
 * Each number can be pending once. Breaking out of foreach leaves the subscriptions active.
 * If $fn throws, the same exception reaches the caller.
 *
 * @api
 * @template T
 * @param non-empty-array<positive-int> $signals
 * @param callable(iterable<int>): T $fn
 * @return T
 * @throws \LogicException without ext-pcntl
 * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
 * @throws Cancelled if the caller is already cancelled outside a shield
 */
function trapSignals(array $signals, callable $fn): mixed
{
    return Internal\SignalTrap::run($signals, $fn);
}

/**
 * Waits for the first of the requested signals and returns its number.
 *
 * @api
 * @param positive-int $signal
 * @param positive-int ...$signals
 * @throws \LogicException without ext-pcntl
 * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
 * @throws Cancelled if the calling task was cancelled while waiting
 */
function awaitSignal(int $signal, int ...$signals): int
{
    return Internal\SignalTrap::run(
        signals: [$signal, ...$signals],
        fn: static fn(Internal\SignalTrap $trap) => $trap->receive(),
    );
}

/**
 * Waits for SIGINT or SIGTERM and returns the signal received.
 *
 * @api
 * @throws \LogicException without ext-pcntl
 * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
 * @throws Cancelled if the calling task was cancelled while waiting
 */
function awaitShutdownSignal(): int
{
    if (!\function_exists('pcntl_signal')) {
        throw new \LogicException('Signals need ext-pcntl.');
    }

    return Internal\SignalTrap::run(
        signals: [SIGINT, SIGTERM],
        fn: static fn(Internal\SignalTrap $trap) => $trap->receive(),
    );
}
