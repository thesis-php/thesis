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

    private ?bool $accepted = null;

    /**
     * @var ?TValue
     */
    private mixed $value = null;

    public function __construct()
    {
        $this->suspension = new Suspension();
    }

    /**
     * @param ?TValue $value
     */
    public function resolve(bool $accepted, mixed $value = null): bool
    {
        if (!$this->suspension->wake()) {
            return false;
        }

        $this->value = $value;
        $this->accepted = $accepted;

        return true;
    }

    /**
     * @param-out ?TValue $value
     * @return bool whether the channel transferred a value
     */
    public function await(mixed &$value = null): bool
    {
        try {
            scope()->waitFor($this->suspension);
        } catch (Cancelled $error) {
            // A transfer or close that woke us first has already taken effect.
            if ($this->accepted === null) {
                throw $error;
            }
        }

        $value = $this->value;

        return $this->accepted === true;
    }
}
