<?php

declare(strict_types=1);

namespace Thesis\Cache\SharedMemory\Internal;

use Thesis\Cache\SharedMemoryException;
use Time\Duration;
use function Thesis\Time\monotonicTime;
use function Thesis\Time\toNs;

/**
 * A matching entry or the slot to replace on a miss. Valid only under the bucket's semaphore.
 *
 * @internal
 */
final readonly class Slot
{
    public const int PER_BUCKET = 4;
    public const int HEADER = 1 + 8 + 4 + 4 + 16;
    private const string EMPTY = "\0";
    private const string READY = "\1";
    private const string LOADING = "\2";

    public static function find(\Shmop $memory, int $offset, int $size, string $key): self
    {
        $now = toNs(monotonicTime());
        $keyLength = \strlen($key);
        $free = null;
        $victim = $offset;
        $oldest = PHP_INT_MAX;

        for ($i = 0; $i < self::PER_BUCKET; ++$i) {
            $position = $offset + $i * $size;
            $header = shmop_read($memory, $position, self::HEADER);
            $state = $header[0];

            if ($state === self::EMPTY) {
                $free ??= $position;

                continue;
            }

            /** @var array{deadline: int, key: int, value: int, written: int} */
            $fields = unpack('Jdeadline/Nkey/Nvalue/Jwritten', $header, offset: 1);

            if ($fields['deadline'] <= $now) {
                $free ??= $position;

                continue;
            }

            if ($state === self::READY && $fields['written'] < $oldest) {
                $oldest = $fields['written'];
                $victim = $position;
            }

            if ($size - self::HEADER < $fields['key'] + $fields['value']) {
                throw new SharedMemoryException('Invalid shared memory cache entry size.');
            }

            $start = $position + self::HEADER;

            if ($fields['key'] !== $keyLength || ($key !== '' && shmop_read($memory, $start, $keyLength) !== $key)) {
                continue;
            }

            return match ($state) {
                self::LOADING => new self($memory, $position, $size, $key, token: substr($header, -16)),
                self::READY => new self($memory, $position, $size, $key, length: $fields['value']),
                default => throw new SharedMemoryException('Invalid shared memory cache entry state.'),
            };
        }

        return new self($memory, $free ?? $victim, $size, $key);
    }

    private function __construct(
        private \Shmop $memory,
        private int $offset,
        private int $size,
        private string $key,
        private ?int $length = null,
        public ?string $token = null,
    ) {}

    public function read(): ?string
    {
        // A length of zero would read the rest of the segment.
        return match ($this->length) {
            null => null,
            0 => '',
            default => shmop_read($this->memory, $this->offset + self::HEADER + \strlen($this->key), $this->length),
        };
    }

    public function delete(): void
    {
        if ($this->length !== null || $this->token !== null) {
            shmop_write($this->memory, self::EMPTY, $this->offset);
        }
    }

    public function reserve(string $token, int $lease): void
    {
        $this->write(self::LOADING, $token, '', $lease);
    }

    public function store(string $value, ?Duration $ttl): void
    {
        $duration = $ttl === null ? PHP_INT_MAX : toNs($ttl);

        if ($duration <= 0) {
            $this->delete();

            return;
        }

        $this->write(self::READY, null, $value, $duration);
    }

    private function write(string $state, ?string $token, string $value, int $duration): void
    {
        if (\strlen($this->key) + \strlen($value) > $this->size - self::HEADER) {
            throw new SharedMemoryException('The key and value do not fit in a shared memory cache slot.');
        }

        $now = toNs(monotonicTime());
        $deadline = $duration > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $duration;
        // A reservation uses the space of the write timestamp for its ownership token.
        $header = pack('JNNa16', $deadline, \strlen($this->key), \strlen($value), $token ?? pack('J', $now));

        // If the writer dies during the copy, the next reader sees an empty slot.
        shmop_write($this->memory, self::EMPTY, $this->offset);
        shmop_write($this->memory, $header . $this->key . $value, $this->offset + 1);
        shmop_write($this->memory, $state, $this->offset);
    }
}
