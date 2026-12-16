<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Channel;
use function Thesis\Async\onSignal;

/**
 * @internal
 * @implements \IteratorAggregate<int, int>
 */
final class SignalTrap implements \IteratorAggregate
{
    /**
     * @template T
     * @param non-empty-array<positive-int> $signals
     * @param callable(self): T $fn
     * @param-immediately-invoked-callable $fn
     * @return T
     * @throws \LogicException without ext-pcntl
     * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
     * @throws Cancelled if the caller is already cancelled outside a shield
     */
    public static function run(array $signals, callable $fn): mixed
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
     * @return \Generator<int, int>
     */
    public function getIterator(): \Generator
    {
        while (true) {
            try {
                $signal = $this->receive();
            } catch (Channel\Closed) {
                return;
            }

            yield $signal;
        }
    }

    /**
     * @throws Channel\Closed if the trap has been released and drained
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function receive(): int
    {
        foreach ($this->pending as $signal) {
            unset($this->pending[$signal]);

            return $signal;
        }

        return $this->receivers->receive();
    }

    private function deliver(int $signal): void
    {
        if ($this->receivers->trySend($signal) === Channel\SendResult::Full) {
            $this->pending[$signal] = $signal;
        }
    }

    private function __clone() {}
}
