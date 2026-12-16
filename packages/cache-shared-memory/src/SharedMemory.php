<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache;
use Thesis\Cache\SharedMemory\Internal\Load;
use Thesis\Cache\SharedMemory\Internal\Segment;
use Thesis\Cache\SharedMemory\Internal\Slot;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Time\toNs;
use function Thesis\Time\us;

/**
 * Stores binary strings in a fixed amount of System V shared memory.
 * Concurrent misses share a load until its lease expires or the slot is evicted.
 * A write invalidates a pending load. Its caller can still receive the result.
 * Only waiting for a semaphore or a pending load suspends the cache itself.
 *
 * @api
 * @implements Cache<string>
 */
final readonly class SharedMemory implements Cache
{
    /**
     * @param int $key a System V key from 1 through 134217727
     * @param int $size segment size in bytes, including the 20-byte header and at least four slots
     * @param int $slotSize bytes per entry, including 33 bytes of metadata
     * @param ?Duration $lease maximum time to reserve a missing key, defaults to 30 seconds
     * @throws \ValueError for an invalid key, size or lease
     * @throws SharedMemoryException if the segment exists or creation fails
     */
    public static function create(int $key, int $size, int $slotSize = 16_384, ?Duration $lease = null): self
    {
        return new self(Segment::create($key, $size, $slotSize, toNs($lease ?? Duration::fromSeconds(30))));
    }

    /**
     * Finishes an interrupted create() with the original settings.
     * Only the owner of the reserved keys may recover a segment. Stop all users first.
     *
     * @throws \ValueError for an invalid key, size or lease
     * @throws SharedMemoryException if the segment is missing, complete, incompatible or cannot be recovered
     */
    public static function recover(int $key, int $size, int $slotSize = 16_384, ?Duration $lease = null): self
    {
        $duration = toNs($lease ?? Duration::fromSeconds(30));

        return new self(Segment::create($key, $size, $slotSize, $duration, recover: true));
    }

    /**
     * @throws \ValueError for an invalid key
     * @throws SharedMemoryException if the segment is missing, inaccessible or incompatible
     */
    public static function open(int $key): self
    {
        return new self(Segment::open($key));
    }

    private function __construct(
        private Segment $segment,
    ) {}

    /**
     * @throws SharedMemoryException if the store fails
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->segment->access($key, static fn(Slot $slot) => $slot->read()) ?? $default;
    }

    /**
     * A pending load counts as a miss and keeps its reservation.
     *
     * @throws SharedMemoryException if the store fails
     */
    public function take(string $key, mixed $default = null): mixed
    {
        return $this->segment->access($key, static function (Slot $slot) {
            $value = $slot->read();

            if ($value !== null) {
                $slot->delete();
            }

            return $value;
        }) ?? $default;
    }

    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): string
    {
        $claim = fn(Slot $slot) => Load::claim($slot, $this->segment->lease);
        $backoff = 100;

        while (true) {
            $result = $this->segment->access($key, $claim);

            if ($result !== null) {
                return \is_string($result) ? $result : $result->run($this->segment, $key, $compute, $ttl);
            }

            delay(us($backoff));
            $backoff = min($backoff * 2, 5000);
        }
    }

    /**
     * @throws SharedMemoryException if the entry exceeds the slot size or the store fails
     */
    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        $this->segment->access($key, static function (Slot $slot) use ($value, $ttl) {
            $slot->store($value, $ttl);
        });
    }

    /**
     * @throws SharedMemoryException if the store fails
     */
    public function delete(string $key): void
    {
        $this->segment->access($key, static function (Slot $slot) {
            $slot->delete();
        });
    }

    /**
     * Removes the segment and its semaphores. Stop all users of this cache first.
     *
     * @throws SharedMemoryException if removal fails
     */
    public function destroy(): void
    {
        $this->segment->destroy();
    }
}
