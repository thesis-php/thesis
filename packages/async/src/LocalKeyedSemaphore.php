<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * Grants permits in arrival order per key. Drops the key when its last holder or waiter leaves.
 *
 * @api
 */
final class LocalKeyedSemaphore implements KeyedSemaphore
{
    /**
     * @var array<array-key, LocalSemaphore> keys in use
     */
    private array $semaphores = [];

    /**
     * @var array<array-key, positive-int> holders and waiters per key in use
     */
    private array $users = [];

    /**
     * @param positive-int $permits per key
     */
    public function __construct(
        private readonly int $permits,
    ) {}

    public function acquire(int|string $key): Lock
    {
        $semaphore = $this->semaphores[$key] ??= new LocalSemaphore($this->permits);
        $this->users[$key] = ($this->users[$key] ?? 0) + 1;

        try {
            $lock = $semaphore->acquire();
        } catch (\Throwable $exception) {
            $this->leave($key);

            throw $exception;
        }

        return new Lock(function () use ($lock, $key) {
            // The destructor would release the inner lock when this callback returns. Hand over the permit first.
            // @infection-ignore MethodCallRemoval
            $lock->release();
            $this->leave($key);
        });
    }

    private function leave(int|string $key): void
    {
        /** @phpstan-ignore offsetAccess.notFound (the key is in use: acquire() has counted the caller) */
        if ($this->users[$key] === 1) {
            unset($this->users[$key], $this->semaphores[$key]);
        } else {
            --$this->users[$key];
        }
    }

    private function __clone() {}
}
