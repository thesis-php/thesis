<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Channel\Internal\Wait;
use Thesis\Async\Channel\SendResult;
use function Thesis\Async\Internal\dequeue;

/**
 * A bounded queue of values from any number of senders to any number of receivers, with backpressure:
 * {@see send()} waits while the buffer is full, {@see receive()} waits while it is empty.
 * With capacity 0 it is a rendezvous: send() waits until a receiver takes the value.
 *
 * Values and waiters are FIFO. A value is handed over to the first waiting receiver directly,
 * unless cancellation woke it first. Once a sender or receiver accepts a value, later cancellation
 * leaves the transfer complete.
 *
 * After {@see close()}, new and waiting senders get {@see Channel\Closed}. Their values are discarded.
 * Receivers drain the buffer before they get the exception passed to close() or, by default, Channel\Closed.
 *
 * send() and receive() that do not have to wait return immediately, without a cancellation check,
 * as do local mutexes with a free permit. {@see trySend()} and {@see tryReceive()} never wait and never
 * throw: trySend() returns {@see SendResult::Closed} on a closed channel, and tryReceive() returns its default
 * on a closed and drained one, so that the next receive() reports the end.
 *
 * Like Go `len(ch)` and `cap(ch)`, `count($channel)` tells how many values are in the buffer and {@see $capacity} how
 * many fit: for metrics and for deciding whether to shed load. Values of waiting
 * senders are not counted, so a rendezvous always has 0.
 *
 * Do not wait for several channels with {@see race()}: two receive() calls may get values in the same tick,
 * and race() keeps only one of them.
 *
 * @api
 * @template T
 * @implements \IteratorAggregate<int, T>
 */
final class Channel implements \IteratorAggregate, \Countable
{
    /**
     * @var \SplQueue<T>
     */
    private readonly \SplQueue $buffer;

    /**
     * @var array<int, Wait<T>>
     */
    private array $receivers = [];

    /**
     * @var array<int, array{Wait<null>, T}>
     */
    private array $senders = [];

    public private(set) bool $isClosed = false;

    private ?\Throwable $reason = null;

    /**
     * @param non-negative-int $capacity how many values may wait in the buffer, 0 for a rendezvous.
     *                                   There is no default: how much a slow receiver may fall behind is a decision.
     */
    public function __construct(
        public readonly int $capacity,
    ) {
        $this->buffer = new \SplQueue();
    }

    /**
     * Waits until there is a receiver or room in the buffer.
     *
     * @param T $value
     * @throws Channel\Closed if the channel closes before delivery. The exception passed to {@see close()},
     *                        if any, is its previous exception.
     * @throws Cancelled if the scope is cancelled while waiting: then the value is not delivered
     */
    public function send(mixed $value): void
    {
        if ($this->isClosed) {
            throw new Channel\Closed($this->reason);
        }

        if ($this->offer($value)) {
            return;
        }

        /** @var Wait<null> */
        $wait = new Wait();
        $id = spl_object_id($wait);
        $this->senders[$id] = [$wait, $value];

        try {
            if (!$wait->await()) {
                throw new Channel\Closed($this->reason);
            }
        } finally {
            unset($this->senders[$id]);
        }
    }

    /**
     * Does not wait and never throws: for values that are better dropped than delayed, such as metrics.
     *
     * Returns {@see SendResult::Closed} for any close reason.
     *
     * @param T $value
     */
    public function trySend(mixed $value): SendResult
    {
        if ($this->isClosed) {
            return SendResult::Closed;
        }

        return $this->offer($value) ? SendResult::Sent : SendResult::Full;
    }

    /**
     * @param T $value
     * @return bool whether the value was handed over to a receiver or buffered
     */
    private function offer(mixed $value): bool
    {
        // A waiting receiver means the buffer is empty: a value goes to the
        // buffer only when there is no one to hand it to.
        while (($receiver = dequeue($this->receivers)) !== null) {
            if ($receiver->resolve(accepted: true, value: $value)) {
                return true;
            }
        }

        $buffer = $this->buffer;

        if (\count($buffer) < $this->capacity) {
            $buffer->enqueue($value);

            return true;
        }

        return false;
    }

    /**
     * Waits until there is a value. Cancellation while waiting consumes no value.
     *
     * @return T
     * @throws Channel\Closed if the channel was closed without a reason and no values remain
     * @throws \Throwable if the channel closed with an exception and no values remain. Throws the same exception.
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function receive(): mixed
    {
        if (!$this->take($value) && !$this->wait($value)) {
            throw $this->reason ?? new Channel\Closed();
        }

        return $value;
    }

    /**
     * Does not wait and never throws: for taking what has piled up without delaying the first value, such as a batch.
     *
     * It returns $default whenever there is no value right now, closed or not: the end, or the reason of
     * {@see close()}, is reported by the next {@see receive()} or `foreach`, so a batch taken before it is not lost.
     *
     * If a value may be null, pass a $default that is not one of them to tell "nothing" apart:
     * `$value = $channel->tryReceive($none = new \stdClass())`, then compare with `=== $none`.
     *
     * @template D
     * @param D $default returned if there is no value right now
     * @return T|D
     */
    public function tryReceive(mixed $default = null): mixed
    {
        return $this->take($value) ? $value : $default;
    }

    /**
     * Wakes all waiters. Senders get {@see Channel\Closed}. Receivers can still drain the buffer.
     * Only the first call sets the reason.
     *
     * @param ?\Throwable $reason why there is nothing more: receivers get it instead of the end once the buffer
     *     is drained, the same object every time
     * @throws \ValueError if $reason is {@see Cancelled}: it would be thrown in receivers whose scope is not cancelled
     */
    public function close(?\Throwable $reason = null): void
    {
        if ($reason instanceof Cancelled) {
            throw new \ValueError(
                message: 'A channel cannot be closed with Cancelled: its receivers are not cancelled. Close it with a regular exception.',
            );
        }

        if ($this->isClosed) {
            return;
        }

        $this->isClosed = true;
        $this->reason = $reason;

        foreach ($this->senders as [$sender]) {
            $sender->resolve(accepted: false);
        }

        $this->senders = [];

        // A waiting receiver means the buffer is empty, so there is nothing left for it.
        foreach ($this->receivers as $receiver) {
            $receiver->resolve(accepted: false);
        }

        $this->receivers = [];
    }

    public function count(): int
    {
        return $this->buffer->count();
    }

    /**
     * Yields values until the channel is closed and the buffer is empty.
     * Once the buffer is empty, iteration rethrows the exception passed to {@see close()}, if any.
     * Cancellation while waiting interrupts iteration without taking a value.
     *
     * @return \Generator<int, T, void, void>
     */
    public function getIterator(): \Generator
    {
        while ($this->take($value) || $this->wait($value)) {
            yield $value;
        }

        if ($this->reason !== null) {
            throw $this->reason;
        }
    }

    /**
     * @phpstan-assert-if-true T $value
     */
    private function take(mixed &$value): bool
    {
        $buffer = $this->buffer;

        if ($buffer->isEmpty()) {
            return $this->takeFromSender($value);
        }

        $received = $buffer->dequeue();

        if ($this->takeFromSender($sent)) {
            $buffer->enqueue($sent);
        }

        $value = $received;

        return true;
    }

    /**
     * @phpstan-assert-if-true T $value
     */
    private function takeFromSender(mixed &$value): bool
    {
        while (($waiting = dequeue($this->senders)) !== null) {
            [$sender, $sent] = $waiting;

            if ($sender->resolve(accepted: true)) {
                $value = $sent;

                return true;
            }
        }

        return false;
    }

    /**
     * @phpstan-assert-if-true T $value
     */
    private function wait(mixed &$value): bool
    {
        if ($this->isClosed) {
            return false;
        }

        /** @var Wait<T> */
        $wait = new Wait();
        $id = spl_object_id($wait);
        $this->receivers[$id] = $wait;

        try {
            return $wait->await($value);
        } finally {
            unset($this->receivers[$id]);
        }
    }

    private function __clone() {}
}
