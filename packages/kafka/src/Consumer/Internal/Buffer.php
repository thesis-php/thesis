<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Channel;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Time\Duration;
use function Thesis\Async\throwIfCancelled;
use function Thesis\Async\timeoutOr;
use function Thesis\Kafka\Internal\nowNs;
use function Thesis\Time\ns;
use function Thesis\Time\toNs;

/**
 * The buffer between the fetch and the reader of a consumer. The fetch
 * pushes values, and {@see read()} gives them to one reader at a time.
 *
 * After {@see close()} or {@see fail()} the buffer gives no other value.
 * The error of {@see fail()} reaches one reader only. Then every
 * {@see read()} throws {@see Exception\ConsumerClosed}.
 *
 * @internal
 */
final class Buffer
{
    /**
     * @var Channel<Delivery|PartitionFailure>
     */
    private readonly Channel $channel;

    /**
     * A value that a reader has taken from the channel and not handed out yet, because its task was cancelled
     * or the time of Poll ended. It goes to the next reader, so no value is lost.
     *
     * @var list<Delivery|PartitionFailure>
     */
    private array $kept = [];

    /**
     * @var ?\WeakReference<\Generator<int, non-empty-list<Consumer\Record>, mixed, void>>
     */
    private ?\WeakReference $reader = null;

    private bool $isClosed = false;

    private ?\Throwable $failure = null;

    /**
     * @param non-negative-int $size how many values wait in the buffer before a push waits
     * @param Duration $pollTimeout how long {@see Consumer\ConsumeMode::Poll} waits for the first value
     */
    public function __construct(
        int $size,
        private readonly Duration $pollTimeout,
    ) {
        $this->channel = new Channel($size);
    }

    /**
     * Waits while the buffer is full. A closed buffer drops the value, because nobody reads it.
     * A cancelled caller has not pushed the value.
     */
    public function push(Delivery|PartitionFailure $value): void
    {
        try {
            $this->channel->send($value);
        } catch (Channel\Closed) {
        }
    }

    /**
     * A value is done when the reader asks for the next value, or when the iteration ends on its own after
     * this value. A value is not done when the reader leaves the loop with break or with an exception.
     *
     * When the task of the reader is cancelled, the cancellation leaves the iteration and the buffer
     * is free for the next reader.
     *
     * @param ?\Closure(non-empty-list<Consumer\Record>): void $delivered
     * @param ?\Closure(Delivery): void $done gets each value that the reader is done with
     * @return iterable<non-empty-list<Consumer\Record>>
     * @throws Exception\ConsumerClosed
     * @throws Exception\ConsumerBusy
     * @throws Exception\DecompressedSizeExceeded when the reader reaches the paused partition
     * @throws \Throwable the error that closed the buffer, once
     */
    public function read(Consumer\ConsumeMode $mode, ?\Closure $delivered = null, ?\Closure $done = null): iterable
    {
        if ($this->isClosed) {
            $this->throwFailure();

            throw new Exception\ConsumerClosed();
        }

        // A reader that is never iterated runs no code. So the buffer is free
        // again when such a reader is destroyed, not only when its iteration ends.
        if ($this->reader?->get() !== null) {
            throw new Exception\ConsumerBusy();
        }

        // Poll waits for the first batch from this call on. A dropped value does not restart the wait.
        $pollUntilNs = nowNs() + toNs($this->pollTimeout);
        $reader = $this->iterate($mode, $pollUntilNs, $delivered, $done);
        $this->reader = \WeakReference::create($reader);

        return $reader;
    }

    /**
     * The reader that waits ends. The values in the buffer are dropped.
     */
    public function close(): void
    {
        if ($this->isClosed) {
            return;
        }

        $this->isClosed = true;
        $this->kept = [];
        $this->channel->close();
    }

    /**
     * Closes the buffer. The reader that waits, or the next reader, gets the error.
     */
    public function fail(\Throwable $error): void
    {
        if ($this->isClosed) {
            return;
        }

        $this->failure = $error;
        $this->close();
    }

    /**
     * @param int $pollUntilNs when Poll stops waiting for the first batch, as {@see nowNs()}
     * @param ?\Closure(non-empty-list<Consumer\Record>): void $delivered
     * @param ?\Closure(Delivery): void $done
     * @return \Generator<int, non-empty-list<Consumer\Record>, mixed, void>
     */
    private function iterate(
        Consumer\ConsumeMode $mode,
        int $pollUntilNs,
        ?\Closure $delivered,
        ?\Closure $done,
    ): \Generator {
        try {
            $yielded = false;

            while (true) {
                $this->throwFailure();

                if ($this->isClosed) {
                    return;
                }

                // After the first batch Poll gives only what is in the buffer now.
                $kept = match ($mode) {
                    Consumer\ConsumeMode::Poll => $yielded ? $this->takeReady() : $this->take($pollUntilNs),
                    Consumer\ConsumeMode::Stream => $this->take(),
                };

                // close() has ended the wait, the time of Poll has ended, or nothing more is in the buffer.
                if ($kept === []) {
                    // A buffer closed by fail() gives its error.
                    $this->throwFailure();

                    return;
                }

                // A value taken by a cancelled reader stays in the buffer for the next one.
                throwIfCancelled();

                $value = $kept[0];
                $this->kept = [];

                if (!$value->cursor->isCurrent) {
                    continue;
                }

                if ($value instanceof PartitionFailure) {
                    throw $value->error;
                }

                if ($delivered !== null) {
                    $delivered($value->batch);
                }

                $yielded = true;

                yield $value->batch;

                // A break or an exception of the reader never gets here.
                if ($done !== null) {
                    $done($value);
                }
            }
        } finally {
            $this->reader = null;
        }
    }

    /**
     * Waits for the next value and moves it to {@see $kept}, unless a value is kept already.
     * The value stays there when the wait is cancelled after it has arrived.
     *
     * @param ?int $untilNs the end of the wait as {@see nowNs()}, null for no end
     * @return list<Delivery|PartitionFailure> the kept value, or no value when the wait has ended or the buffer is closed
     */
    private function take(?int $untilNs = null): array
    {
        if ($this->takeReady() !== []) {
            return $this->kept;
        }

        $receive = function () {
            try {
                $this->kept = [$this->channel->receive()];
            } catch (Channel\Closed) {
            }
        };

        if ($untilNs === null) {
            $receive();
        } else {
            timeoutOr(ns(max($untilNs - nowNs(), 0)), $receive);
        }

        // close() came after the value: a closed buffer gives no value.
        if ($this->isClosed) {
            $this->kept = [];
        }

        return $this->kept;
    }

    /**
     * Moves a value that is in the buffer now to {@see $kept}, without a wait, unless a value is kept already.
     *
     * @return list<Delivery|PartitionFailure> the kept value, or no value when the buffer has none now
     */
    private function takeReady(): array
    {
        if ($this->kept === []) {
            $value = $this->channel->tryReceive();

            if ($value !== null) {
                $this->kept = [$value];
            }
        }

        return $this->kept;
    }

    private function throwFailure(): void
    {
        $failure = $this->failure;
        $this->failure = null;

        if ($failure !== null) {
            throw $failure;
        }
    }
}
