<?php

declare(strict_types=1);

namespace Thesis\Cache\SharedMemory\Internal;

use Thesis\Async\ScopedValue;
use Time\Duration;

/**
 * @internal
 */
final readonly class Load
{
    /**
     * A hit, a new reservation, or null to wait for the current owner.
     */
    public static function claim(Slot $slot, int $lease): null|string|self
    {
        if (($value = $slot->read()) !== null) {
            return $value;
        }

        if ($slot->token !== null) {
            if (\in_array($slot->token, self::active()->get(), strict: true)) {
                throw new \LogicException('A load cannot wait for itself.');
            }

            return null;
        }

        $token = random_bytes(16);
        $slot->reserve($token, $lease);

        return new self($token);
    }

    /**
     * @return ScopedValue<list<string>>
     */
    private static function active(): ScopedValue
    {
        /** @var ScopedValue<list<string>> $loads */
        static $loads = new ScopedValue([]);

        return $loads;
    }

    private function __construct(
        private string $token,
    ) {}

    /**
     * @param callable(string): string $compute
     * @param null|Duration|(callable(string): ?Duration) $ttl
     */
    public function run(Segment $segment, string $key, callable $compute, null|Duration|callable $ttl): string
    {
        $active = self::active();
        $load = static function () use ($compute, $key, $ttl) {
            $value = $compute($key);

            return [$value, \is_callable($ttl) ? $ttl($value) : $ttl];
        };

        try {
            [$value, $duration] = $active->with([...$active->get(), $this->token], $load);
            $segment->access($key, function (Slot $slot) use ($value, $duration) {
                if ($slot->token === $this->token) {
                    $slot->store($value, $duration);
                }
            });

            return $value;
        } catch (\Throwable $error) {
            try {
                $segment->access($key, function (Slot $slot) {
                    if ($slot->token === $this->token) {
                        $slot->delete();
                    }
                });
            } catch (\Throwable) {
                // Expiry reclaims the reservation if cancellation or a storage error prevents cleanup.
            }

            throw $error;
        }
    }
}
