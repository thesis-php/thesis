<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Group;
use Thesis\Async\LocalMutex;
use function Thesis\Async\async;
use function Thesis\Async\synchronized;
use function Thesis\Async\throwIfCancelled;

/**
 * The worker pool behind `Thesis\Async\each()` and `Thesis\Async\map()`: at most $concurrency tasks,
 * each takes the next item once it is done with the previous one.
 *
 * Workers are started lazily: a new one only when the item just taken leaves no other worker free,
 * so a short iterable does not start $concurrency tasks.
 *
 * The iterator is shared, so it is advanced under a mutex: a generator may suspend (fetch the next page),
 * and another worker must not resume it meanwhile. An array cannot suspend, so it is advanced without one.
 *
 * @internal
 * @template K
 * @template T
 */
final class Workers
{
    private int $workers = 0;

    private bool $started = false;

    /**
     * workers that are inside $fn.
     */
    private int $busy = 0;

    /**
     * @template TKey
     * @template TValue
     * @param iterable<TKey, TValue> $items
     * @param positive-int $concurrency
     * @param \Closure(TValue, TKey): mixed $fn
     */
    public static function run(iterable $items, int $concurrency, \Closure $fn): void
    {
        async(static function (Group $group) use ($items, $concurrency, $fn) {
            // A single worker or a non-suspending array never contends for the iterator mutex.
            // @infection-ignore LogicalOr
            $mutex = $concurrency === 1 || \is_array($items) ? null : new LocalMutex();
            new self(
                group: $group,
                items: (static fn() => yield from $items)(),
                mutex: $mutex,
                concurrency: $concurrency,
                fn: $fn,
            )->spawn();
        });
    }

    /**
     * @param \Generator<K, T> $items
     * @param ?LocalMutex $mutex guards advancing the iterator, or null for one worker or an array
     * @param positive-int $concurrency
     * @param \Closure(T, K): mixed $fn
     */
    private function __construct(
        private readonly Group $group,
        private readonly \Generator $items,
        private readonly ?LocalMutex $mutex,
        private readonly int $concurrency,
        private readonly \Closure $fn,
    ) {}

    private function spawn(): void
    {
        ++$this->workers;
        $this->group->task($this->work(...));
    }

    private function work(): void
    {
        try {
            while (($next = $this->take()) !== null) {
                // Started before $fn, which may wait: the next item is taken while this one is being processed.
                // A worker that turns out to be unneeded finds the items exhausted and returns.
                throwIfCancelled();

                if (++$this->busy === $this->workers && $this->workers < $this->concurrency) {
                    $this->spawn();
                }

                ($this->fn)($next[0], $next[1]);

                // Release this item before pulling another: its destructor can suspend.
                unset($next);
                --$this->busy;
            }
        } catch (\Throwable $error) {
            // Releasing the current item can suspend as this frame unwinds. Stop other workers before that.
            \assert($this->group instanceof Task);
            $this->group->cancelChildrenForCleanup();

            throw $error;
        }
    }

    /**
     * @return ?array{T, K} null once the items are exhausted
     */
    private function take(): ?array
    {
        if ($this->mutex === null) {
            return $this->pull();
        }

        return synchronized($this->mutex, $this->pull(...));
    }

    /**
     * @return ?array{T, K}
     */
    private function pull(): ?array
    {
        // After a failure the group cancels its tasks, but a lock handed over just before wins over cancellation,
        // and a $fn that catches Cancelled returns normally: nothing more is pulled then.
        throwIfCancelled();

        // A generator is started by valid(): next() is called only from the second item on,
        // so an item is pulled when it is taken, not ahead of it.
        if ($this->started) {
            $this->items->next();
        } else {
            $this->started = true;
        }

        if (!$this->items->valid()) {
            return null;
        }

        return [$this->items->current(), $this->items->key()];
    }
}
