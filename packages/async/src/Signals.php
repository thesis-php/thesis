<?php

declare(strict_types=1);

namespace Thesis\Async;

use function Thesis\Async\Internal\scope;

/**
 * Receives signals caught during {@see self::trap()}, keeping one pending delivery per signal number.
 *
 * @api
 */
final class Signals
{
    /**
     * Subscribes before calling $fn and releases every subscription when $fn exits.
     * If $fn throws, the same exception reaches the caller.
     *
     * @template T
     * @param non-empty-array<positive-int> $signals
     * @param callable(self): T $fn
     * @param-immediately-invoked-callable $fn
     * @return T
     * @throws \LogicException without ext-pcntl
     * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
     * @throws Cancelled if the caller is already cancelled outside a shield
     */
    public static function trap(array $signals, callable $fn): mixed
    {
        scope();
        $trap = new self();
        $release = [];

        try {
            foreach (array_unique($signals) as $signal) {
                $release[] = onSignal($signal, $trap->deliver(...));
            }

            return $fn($trap);
        } finally {
            foreach ($release as $unsubscribe) {
                $unsubscribe();
            }

            $trap->receivers->close();
        }
    }

    /**
     * @var array<int, int>
     */
    private array $pending = [];

    /**
     * @var Channel<int>
     */
    private readonly Channel $receivers;

    private function __construct()
    {
        // The buffer has no room at zero or below. Zero is the supported rendezvous capacity.
        // @infection-ignore DecrementInteger
        $this->receivers = new Channel(capacity: 0);
    }

    /**
     * Returns the oldest pending signal or waits for the next delivery.
     *
     * @throws \LogicException if the trap has been released and drained
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function receive(): int
    {
        foreach ($this->pending as $signal) {
            unset($this->pending[$signal]);

            return $signal;
        }

        try {
            return $this->receivers->receive();
        } catch (Channel\Closed) {
            throw new \LogicException('The signal trap has been released.');
        }
    }

    private function deliver(int $signal): void
    {
        if ($this->receivers->trySend($signal) === Channel\SendResult::Full) {
            $this->pending[$signal] = $signal;
        }
    }

    private function __clone() {}
}
