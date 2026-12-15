<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache\Internal\Entry;
use Thesis\Cache\Internal\Expiries;
use Thesis\Cache\Internal\Expiry;
use Thesis\Cache\Internal\Load;
use Thesis\Cache\Internal\Missing;
use Time\Duration;
use function Thesis\Async\now;
use function Thesis\Async\synchronized;
use function Thesis\Time\toNs;

/**
 * Stores values in memory and evicts the least recently used entry at capacity.
 * Entries expire lazily on the async clock. A deadline beyond its range keeps the entry indefinitely.
 * Concurrent misses and writes take turns per key. The loading fiber may reenter.
 * Only waiting for a turn checks cancellation. An interrupted wait leaves the key unchanged.
 *
 * @api
 * @template V
 * @implements LoadingCache<V>
 */
final class LocalCache implements LoadingCache, \Countable
{
    /**
     * @var array<array-key, Load>
     */
    private array $loads = [];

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
     * Dead nodes are discarded at the top or during a rebuild.
     *
     * @var Expiries<V>
     */
    private Expiries $expiries;

    private int $entriesWithTtl = 0;

    /**
     * @param ?positive-int $capacity the maximum number of entries, null for no limit
     */
    public function __construct(
        private readonly ?int $capacity = null,
    ) {
        $this->expiries = new Expiries();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->entries[$key] ?? null;

        while ($entry !== null && $entry->hasExpired(toNs(now()))) {
            $this->remove($entry);
            // The destructor may suspend and let another task fill the key before we report a miss.
            unset($entry);
            $entry = $this->entries[$key] ?? null;
        }

        if ($entry === null) {
            return $default;
        }

        if ($entry !== $this->mostRecentlyUsed) {
            $this->unlink($entry);
            $this->link($entry);
        }

        return $entry->value;
    }

    public function getOrCompute(string $key, callable $compute, ?Duration $ttl = null): mixed
    {
        $value = $this->get($key, Missing::Value);

        if ($value !== Missing::Value) {
            return $value;
        }

        $busy = isset($this->loads[$key]);

        return $this->inTurn($key, function () use ($key, $compute, $ttl, $busy) {
            if ($busy) {
                $value = $this->get($key, Missing::Value);

                if ($value !== Missing::Value) {
                    return $value;
                }
            }

            $value = $compute($key);
            $this->store($key, $value, $ttl);

            return $value;
        });
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        if (!isset($this->loads[$key])) {
            $this->store($key, $value, $ttl);
        } else {
            $this->inTurn($key, fn() => $this->store($key, $value, $ttl));
        }
    }

    /**
     * @param V $value
     */
    private function store(string $key, mixed $value, ?Duration $ttl): void
    {
        $now = toNs(now());
        $expiresAt = $ttl === null ? null : self::expiresAt($now, toNs($ttl));
        // The entries that leave the cache are held by local variables until store() returns: the destructor
        // of a value may suspend the fiber, and another set() must not find the cache half-changed.
        $replaced = $this->entries[$key] ?? null;

        if ($replaced !== null) {
            $this->remove($replaced);
        }

        $expired = $this->dropExpired($now);

        if ($expiresAt === false) {
            return;
        }

        $entry = new Entry($key, $value, $expiresAt);
        $this->entries[$key] = $entry;
        $this->link($entry);

        if ($expiresAt !== null) {
            $this->expiries->insert(new Expiry($expiresAt, \WeakReference::create($entry)));
        }

        $evicted = null;

        if ($this->capacity !== null && \count($this->entries) > $this->capacity) {
            $evicted = $this->leastRecentlyUsed;
            \assert($evicted !== null);
            $this->remove($evicted);
        }

        // Frees the memory of the dead nodes of the heap: when and whether it is rebuilt changes no entry.
        // @infection-ignore DecrementInteger, IncrementInteger, GreaterThan, GreaterThanNegotiation, MethodCallRemoval
        if ($this->expiries->count() > 2 * $this->entriesWithTtl) {
            $this->rebuildExpiries();
        }
    }

    public function delete(string $key): void
    {
        if (!isset($this->loads[$key])) {
            $this->deleteEntry($key);
        } else {
            $this->inTurn($key, fn() => $this->deleteEntry($key));
        }
    }

    private function deleteEntry(string $key): void
    {
        if (isset($this->entries[$key])) {
            $this->remove($this->entries[$key]);
        }
    }

    /**
     * The number of entries that have not expired. Drops the expired ones first, like set().
     */
    public function count(): int
    {
        $expired = $this->dropExpired(toNs(now()));

        return \count($this->entries);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function inTurn(string $key, callable $fn): mixed
    {
        $load = $this->loads[$key] ??= new Load();
        ++$load->users;

        try {
            return synchronized($load->mutex, $fn);
        } finally {
            // Keep the queue while the next caller owns a permit but has yet to resume.
            if (--$load->users === 0) {
                unset($this->loads[$key]);
            }
        }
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
        $this->unlink($entry);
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

        // only decides when the heap of expiries is rebuilt, see set()
        // @infection-ignore NotIdentical, Increment
        if ($entry->expiresAt !== null) {
            ++$this->entriesWithTtl;
        }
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

        // only decides when the heap of expiries is rebuilt, see set()
        // @infection-ignore NotIdentical, Decrement
        if ($entry->expiresAt !== null) {
            --$this->entriesWithTtl;
        }
    }

    /**
     * @param Entry<V> $entry
     */
    private function isCached(Entry $entry): bool
    {
        return ($this->entries[$entry->key] ?? null) === $entry;
    }

    /**
     * @return list<Entry<V>> the dropped entries, for the caller to free once the cache is consistent
     */
    private function dropExpired(int $now): array
    {
        $dropped = [];

        while (!$this->expiries->isEmpty() && $this->expiries->top()->at <= $now) {
            $entry = $this->expiries->extract()->entry->get();

            if ($entry !== null && $this->isCached($entry)) {
                $this->remove($entry);
                $dropped[] = $entry;
            }
        }

        return $dropped;
    }

    private function rebuildExpiries(): void
    {
        /** @var Expiries<V> */
        $expiries = new Expiries();

        foreach ($this->expiries as $expiry) {
            $entry = $expiry->entry->get();

            if ($entry !== null && $this->isCached($entry)) {
                $expiries->insert($expiry);
            }
        }

        $this->expiries = $expiries;
    }

    private function __clone() {}
}
