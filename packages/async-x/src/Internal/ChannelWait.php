<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;

/**
 * @internal
 * @template TValue
 */
final class ChannelWait
{
    private readonly Suspension $suspension;

    public private(set) bool $accepted = false;

    private bool $closed = false;

    /**
     * @var ?TValue
     */
    private mixed $value = null;

    public function __construct()
    {
        $this->suspension = new Suspension();
    }

    /**
     * @param TValue $value
     */
    public function accept(mixed $value): bool
    {
        if (!$this->suspension->wake()) {
            return false;
        }

        $this->value = $value;
        $this->accepted = true;

        return true;
    }

    public function wakeClosed(): void
    {
        $this->closed = $this->suspension->wake();
    }

    /**
     * @return ?TValue
     */
    public function await(): mixed
    {
        try {
            scope()->waitFor($this->suspension);
        } catch (Cancelled $error) {
            // A transfer or close that woke us first has already taken effect.
            if (!$this->accepted && !$this->closed) {
                throw $error;
            }
        }

        return $this->value;
    }
}
