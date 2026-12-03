<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;
use function Thesis\Time\monotonicTime;
use function Thesis\Time\sleep;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 */
final class Clock
{
    private Duration $shift = ZERO_DURATION;

    private ?Duration $virtualNow = null;

    /**
     * @var non-negative-int
     */
    private int $virtualTimeLevel = 0;

    public bool $isVirtual {
        get => $this->virtualNow !== null;
    }

    public Duration $now {
        get {
            if ($this->virtualNow !== null) {
                return $this->virtualNow;
            }

            $now = monotonicTime();

            return $this->shift === ZERO_DURATION ? $now : $now->add($this->shift);
        }
    }

    /**
     * @template T
     * @param callable(): T $body
     * @return T
     */
    public function virtualTime(callable $body): mixed
    {
        $this->virtualNow ??= $this->now;

        ++$this->virtualTimeLevel;

        try {
            return $body();
        } finally {
            if (--$this->virtualTimeLevel === 0) {
                $this->shift = $this->now->sub(monotonicTime());
                $this->virtualNow = null;
            }
        }
    }

    public function advanceTo(Duration $deadline): void
    {
        $this->virtualNow = max($this->now, $deadline);
    }

    public function block(Duration $duration): void
    {
        if ($this->virtualNow === null) {
            sleep($duration);
        } else {
            $this->virtualNow = $this->virtualNow->add($duration);
        }
    }
}
