<?php

declare(strict_types=1);

namespace Thesis\Cache\SharedMemory\Internal;

use Thesis\Cache\SharedMemoryException;
use function Thesis\Async\delay;
use function Thesis\exceptionally;
use function Thesis\Time\us;

/**
 * @internal
 */
final readonly class Segment
{
    private const string MAGIC = "THCACHE\1";
    private const int HEADER = 8 + 4 + 8;
    private const int SHARDS = 16;

    public static function create(int $key, int $size, int $slotSize, int $lease, bool $recover = false): self
    {
        self::checkKey($key);

        if (!self::validLayout($size, $slotSize, $lease)) {
            throw new \ValueError('Provide a positive lease and enough space for the header and four slots.');
        }

        $header = self::MAGIC . pack('NJ', $slotSize, $lease);

        if ($recover) {
            $memory = self::attach($key, 'w', size: 0);
            self::checkIncomplete($memory, $size, $header);
        } else {
            $memory = self::attach($key, 'n', $size);
        }

        try {
            $segment = new self($memory, $key, $slotSize, $lease, creating: true);
            // Publish the cache with a single byte after the rest of the header is in place.
            shmop_write($memory, substr($header, 1), 1);
            shmop_write($memory, $header[0], 0);

            return $segment;
        } catch (\Throwable $failure) {
            if (!$recover) {
                @shmop_delete($memory);
            }

            throw $failure;
        }
    }

    private static function checkIncomplete(\Shmop $memory, int $size, string $header): void
    {
        if (shmop_size($memory) !== $size || shmop_read($memory, 0, 1) !== "\0") {
            throw new SharedMemoryException('Expected an incomplete cache segment of the original size.');
        }

        // A killed copy can leave any of the bytes in the new segment at zero.
        $actual = shmop_read($memory, 0, self::HEADER);

        for ($i = 1; $i < self::HEADER; ++$i) {
            if ($actual[$i] !== "\0" && $actual[$i] !== $header[$i]) {
                throw new SharedMemoryException('The incomplete cache header does not match the settings.');
            }
        }

        $chunk = 1024 * 1024;

        for ($offset = self::HEADER; $offset < $size; $offset += $chunk) {
            $length = min($chunk, $size - $offset);

            if (strspn(shmop_read($memory, $offset, $length), "\0") !== $length) {
                throw new SharedMemoryException('An incomplete cache cannot contain data.');
            }
        }
    }

    public static function open(int $key): self
    {
        self::checkKey($key);
        $memory = self::attach($key, 'w', size: 0);
        $size = shmop_size($memory);

        if ($size < self::HEADER || shmop_read($memory, 0, \strlen(self::MAGIC)) !== self::MAGIC) {
            throw new SharedMemoryException('Missing or incompatible shared memory cache header.');
        }

        /** @var array{size: int, lease: int} */
        $fields = unpack('Nsize/Jlease', shmop_read($memory, 0, self::HEADER), \strlen(self::MAGIC));

        if (!self::validLayout($size, $fields['size'], $fields['lease'])) {
            throw new SharedMemoryException('Invalid shared memory cache layout.');
        }

        return new self($memory, $key, $fields['size'], $fields['lease'], creating: false);
    }

    private static function checkKey(int $key): void
    {
        if ($key < 1 || $key > 0x07_FF_FF_FF) {
            throw new \ValueError('The cache key must be between 1 and 134217727.');
        }
    }

    private static function validLayout(int $size, int $slotSize, int $lease): bool
    {
        return $lease > 0
            && $slotSize > Slot::HEADER
            && $slotSize <= 0x7F_FF_FF_FF
            && $size >= self::HEADER + Slot::PER_BUCKET * $slotSize;
    }

    /**
     * @param 'n'|'w' $mode
     */
    private static function attach(int $key, string $mode, int $size): \Shmop
    {
        try {
            return exceptionally(static fn() => shmop_open($key, $mode, $mode === 'n' ? 0o600 : 0, $size));
        } catch (\ErrorException $error) {
            throw new SharedMemoryException($error->getMessage(), previous: $error);
        }
    }

    private int $buckets;

    /**
     * @var non-empty-list<\SysvSemaphore>
     */
    private array $semaphores;

    private function __construct(
        private \Shmop $memory,
        int $key,
        private int $slotSize,
        public int $lease,
        bool $creating,
    ) {
        $this->buckets = intdiv(shmop_size($memory) - self::HEADER, Slot::PER_BUCKET * $slotSize);
        $semaphores = [];

        try {
            for ($i = 0; $i < min(self::SHARDS, $this->buckets); ++$i) {
                $id = $key * self::SHARDS + $i;
                $semaphores[] = exceptionally(static fn() => sem_get($id, permissions: 0o600));
            }
        } catch (\ErrorException $error) {
            if ($creating) {
                foreach ($semaphores as $semaphore) {
                    @sem_remove($semaphore);
                }
            }

            throw new SharedMemoryException($error->getMessage(), previous: $error);
        }

        \assert($semaphores !== []);
        $this->semaphores = $semaphores;
    }

    /**
     * The operation must never suspend or call user code.
     *
     * @template T
     * @param callable(Slot): T $operation
     * @return T
     */
    public function access(string $key, callable $operation): mixed
    {
        $bucket = crc32($key) % $this->buckets;
        $shard = $bucket % \count($this->semaphores);
        \assert(isset($this->semaphores[$shard]));
        $semaphore = $this->semaphores[$shard];
        $backoff = 10;

        while (true) {
            // A user handler can swallow the warning that distinguishes failure from contention.
            set_error_handler(null);

            try {
                error_clear_last();

                if (@sem_acquire($semaphore, non_blocking: true)) {
                    break;
                }

                if (($error = error_get_last()) !== null) {
                    throw new SharedMemoryException($error['message']);
                }
            } finally {
                restore_error_handler();
            }

            delay(us($backoff));
            $backoff = min($backoff * 2, 1000);
        }

        try {
            $offset = self::HEADER + $bucket * Slot::PER_BUCKET * $this->slotSize;

            return $operation(Slot::find($this->memory, $offset, $this->slotSize, $key));
        } finally {
            error_clear_last();

            if (!@sem_release($semaphore)) {
                throw new SharedMemoryException(error_get_last()['message'] ?? 'Cannot release the cache semaphore.');
            }
        }
    }

    public function destroy(): void
    {
        $failure = null;

        try {
            exceptionally(fn() => shmop_delete($this->memory));
        } catch (\ErrorException $error) {
            $failure = $error;
        }

        foreach ($this->semaphores as $semaphore) {
            try {
                exceptionally(static fn() => sem_remove($semaphore));
            } catch (\ErrorException $error) {
                $failure ??= $error;
            }
        }

        if ($failure !== null) {
            throw new SharedMemoryException($failure->getMessage(), previous: $failure);
        }
    }
}
