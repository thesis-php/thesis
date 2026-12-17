<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Thesis\Async\TimedOut;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

/**
 * A wait with a time limit. Create it with {@see Kafka::poll()}.
 *
 * @internal
 * @template T
 */
final readonly class Poll
{
    private const string DEFAULT_EXPECTED = 'a value that the condition accepts';

    private Duration $timeout;

    /**
     * @param \Closure(): T $probe
     * @param non-empty-string $expected
     * @param ?Duration $timeout 10 s if null
     * @param ?\Closure(T): string $describe
     */
    public function __construct(
        private \Closure $probe,
        private string $expected = self::DEFAULT_EXPECTED,
        ?Duration $timeout = null,
        private ?\Closure $describe = null,
    ) {
        $this->timeout = $timeout ?? sec(10);
    }

    /**
     * Says what the wait waits for. The failure message shows it.
     *
     * @param non-empty-string $expected
     * @return self<T>
     */
    public function expecting(string $expected): self
    {
        return clone($this, ['expected' => $expected]);
    }

    /**
     * @return self<T>
     */
    public function within(Duration $timeout): self
    {
        return clone($this, ['timeout' => $timeout]);
    }

    /**
     * Describes the last value of the probe for the failure message.
     *
     * @param \Closure(T): string $describe
     * @return self<T>
     */
    public function describedBy(\Closure $describe): self
    {
        return clone($this, ['describe' => $describe]);
    }

    /**
     * Calls the probe every 200 ms until $condition accepts its result, and returns this result.
     * The probe runs in a task that the time limit cancels.
     *
     * @param \Closure(T): bool $condition
     * @return T
     * @throws WaitTimedOut if the time limit ends first
     */
    public function until(\Closure $condition): mixed
    {
        $seen = 'nothing';

        try {
            return timeout($this->timeout, function () use ($condition, &$seen) {
                while (true) {
                    $value = ($this->probe)();

                    if ($condition($value)) {
                        return $value;
                    }

                    $seen = $this->describe === null ? get_debug_type($value) : ($this->describe)($value);

                    delay(ms(200));
                }
            });
        } catch (TimedOut $timedOut) {
            // A time limit inside the probe is not the limit of this wait.
            if ($timedOut->timeout !== $this->timeout) {
                throw $timedOut;
            }

            throw new WaitTimedOut($this->expected, $seen, $this->timeout, $timedOut);
        }
    }
}
