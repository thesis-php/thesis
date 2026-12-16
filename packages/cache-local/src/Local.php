<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Async\Cancelled;
use Thesis\Async\KeyedMutex;
use Thesis\Cache;
use Thesis\Cache\Local\Internal\Entry;
use Time\Duration;
use function Thesis\Async\now;
use function Thesis\Async\synchronizedKey;
use function Thesis\Time\toNs;

/**
 * Stores values in memory and evicts the least recently used entry at capacity.
 * Entries expire lazily on the async clock. A deadline beyond its range keeps the entry indefinitely.
 * Concurrent misses and writes take turns per key. The loading fiber may reenter.
 * Only waiting for a turn checks cancellation. An interrupted wait leaves the key unchanged.
 *
 * @api
 * @template V
 * @implements Cache<V>
 */
final class Local implements Cache, \Countable
{
    private readonly KeyedMutex $mutex;

    /**
     * A numeric string key becomes an int here: a key is taken from an entry, never from this array.
     *
     * @var array<array-key, Entry<V>>
     */
    private array $entries = [];

    /**
     * @var ?Entry<V>
     */
    private ?Entry $leastRecentlyUsed = null;

    /**
     * @var ?Entry<V>
     */
    private ?Entry $mostRecentlyUsed = null;

    /**
     * Negated deadlines give earlier entries higher priority. A queued expiry must not keep its value alive.
     *
     * @var \SplPriorityQueue<int, \WeakReference<Entry<V>>>
     */
    private \SplPriorityQueue $expiries;

    private int $entriesWithTtl = 0;

    /**
     * @param ?positive-int $capacity the maximum number of entries, null for no limit
     */
    public function __construct(
        private readonly ?int $capacity = null,
    ) {
        $this->expiries = new \SplPriorityQueue();
        $this->mutex = new KeyedMutex();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->find($key);

        return $entry === null ? $default : $entry->value;
    }

    /**
     * @return ?Entry<V>
     */
    private function find(string $key): ?Entry
    {
        while (($entry = $this->entries[$key] ?? null) !== null) {
            if ($entry->hasExpired()) {
                $this->remove($entry);
                // The destructor may suspend and let another task fill the key before we report a miss.
                unset($entry);

                continue;
            }

            if ($this->capacity !== null && $entry !== $this->mostRecentlyUsed) {
                $this->unlink($entry);
                $this->link($entry);
            }

            return $entry;
        }

        return null;
    }

    /**
     * @throws Cancelled if cancellation interrupts the wait for another load of this key
     */
    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        if (($entry = $this->find($key)) !== null) {
            return $entry->value;
        }

        return synchronizedKey($this->mutex, $key, function () use ($key, $compute, $ttl) {
            if (($entry = $this->find($key)) !== null) {
                return $entry->value;
            }

            $value = $compute($key);
            $this->store($key, $value, \is_callable($ttl) ? $ttl($value) : $ttl);

            return $value;
        });
    }

    /**
     * @throws Cancelled if cancellation interrupts the wait for this key, before changing it
     */
    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        if (!$this->mutex->isLocked($key)) {
            $this->store($key, $value, $ttl);
        } else {
            synchronizedKey($this->mutex, $key, fn() => $this->store($key, $value, $ttl));
        }
    }

    /**
     * @param V $value
     */
    private function store(string $key, mixed $value, ?Duration $ttl): void
    {
        // Keep removed entries until the cache is consistent. Their destructors may suspend the fiber.
        $expiresAt = null;

        if ($ttl !== null || !$this->expiries->isEmpty()) {
            $now = toNs(now());
            $expiresAt = $ttl === null ? null : self::expiresAt($now, toNs($ttl));
            $expired = $this->dropExpired($now);
        }

        $replaced = $this->entries[$key] ?? null;

        if ($replaced !== null) {
            $this->remove($replaced);
        }

        if ($expiresAt === false) {
            return;
        }

        $entry = new Entry($key, $value, $expiresAt);
        $this->entries[$key] = $entry;

        if ($expiresAt !== null) {
            $this->expiries->insert(\WeakReference::create($entry), -$expiresAt);
            ++$this->entriesWithTtl;
        }

        if ($this->capacity === null) {
            return;
        }

        $this->link($entry);

        if (\count($this->entries) > $this->capacity) {
            $evicted = $this->leastRecentlyUsed;
            \assert($evicted !== null);
            $this->remove($evicted);
        }
    }

    /**
     * @throws Cancelled if cancellation interrupts the wait for this key, before changing it
     */
    public function delete(string $key): void
    {
        if (!$this->mutex->isLocked($key)) {
            $this->deleteEntry($key);
        } else {
            synchronizedKey($this->mutex, $key, fn() => $this->deleteEntry($key));
        }
    }

    /**
     * @return ?Entry<V> keep the value alive until synchronizedKey() releases the lock
     */
    private function deleteEntry(string $key): ?Entry
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry !== null) {
            $this->remove($entry);
        }

        return $entry;
    }

    /**
     * The number of entries that have not expired. Drops the expired ones first, like set().
     */
    public function count(): int
    {
        if (!$this->expiries->isEmpty()) {
            $expired = $this->dropExpired(toNs(now()));
        }

        return \count($this->entries);
    }

    /**
     * @return int|false|null false if the TTL is not positive (the entry is deleted), null for no expiry
     */
    private static function expiresAt(int $now, int $ttl): null|int|false
    {
        if ($ttl <= 0) {
            return false;
        }

        // At equality the deadline fits, but the Duration clock cannot reach PHP_INT_MAX nanoseconds.
        // @infection-ignore GreaterThan
        return $now > PHP_INT_MAX - $ttl ? null : $now + $ttl;
    }

    /**
     * @param Entry<V> $entry
     */
    private function remove(Entry $entry): void
    {
        $this->detach($entry);

        if ($entry->expiresAt !== null) {
            $this->compactExpiries(removed: 1);
        }
    }

    /**
     * @param Entry<V> $entry
     */
    private function detach(Entry $entry): void
    {
        if ($this->capacity !== null) {
            $this->unlink($entry);
        }

        unset($this->entries[$entry->key]);
    }

    /**
     * Makes $entry the most recently used. It is new or unlinked, so it has no neighbours yet.
     *
     * @param Entry<V> $entry
     */
    private function link(Entry $entry): void
    {
        if ($this->mostRecentlyUsed === null) {
            $this->leastRecentlyUsed = $entry;
        } else {
            $entry->olderKey = $this->mostRecentlyUsed->key;
            $this->mostRecentlyUsed->newer = $entry;
        }

        $this->mostRecentlyUsed = $entry;
    }

    /**
     * @param Entry<V> $entry
     */
    private function unlink(Entry $entry): void
    {
        // @phpstan-ignore offsetAccess.notFound (the older entry is linked, so it is in the index)
        $older = $entry->olderKey === null ? null : $this->entries[$entry->olderKey];
        $newer = $entry->newer;

        if ($older === null) {
            $this->leastRecentlyUsed = $newer;
        } else {
            $older->newer = $newer;
        }

        if ($newer === null) {
            $this->mostRecentlyUsed = $older;
        } else {
            $newer->olderKey = $entry->olderKey;
        }

        $entry->newer = null;
        $entry->olderKey = null;
    }

    /**
     * A removed entry may still be alive in store() until its replacement is in place.
     *
     * @param \WeakReference<Entry<V>> $reference
     * @return ?Entry<V>
     */
    private function queuedEntry(\WeakReference $reference): ?Entry
    {
        $entry = $reference->get();

        return $entry !== null && ($this->entries[$entry->key] ?? null) === $entry ? $entry : null;
    }

    /**
     * @return list<Entry<V>> the dropped entries, for the caller to free once the cache is consistent
     */
    private function dropExpired(int $now): array
    {
        $dropped = [];

        while (!$this->expiries->isEmpty()) {
            /** @var \WeakReference<Entry<V>> */
            $reference = $this->expiries->top();
            $entry = $this->queuedEntry($reference);

            if ($entry !== null && $entry->expiresAt > $now) {
                break;
            }

            $this->expiries->extract();

            if ($entry !== null) {
                $this->detach($entry);
                $dropped[] = $entry;
            }
        }

        if ($dropped !== []) {
            $this->compactExpiries(removed: \count($dropped));
        }

        return $dropped;
    }

    private function compactExpiries(int $removed): void
    {
        $this->entriesWithTtl -= $removed;

        if ($this->expiries->count() <= 2 * $this->entriesWithTtl) {
            return;
        }

        $old = $this->expiries;
        $this->expiries = new \SplPriorityQueue();

        foreach ($old as $reference) {
            $entry = $this->queuedEntry($reference);

            if ($entry !== null) {
                \assert($entry->expiresAt !== null);
                $this->expiries->insert($reference, -$entry->expiresAt);
            }
        }
    }

    private function __clone() {}
}
