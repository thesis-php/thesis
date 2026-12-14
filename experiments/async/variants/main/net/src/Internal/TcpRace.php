<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

use Thesis\Async\Channel;
use Thesis\Async\Group;
use Thesis\Net\Socket;
use function Thesis\Async\async;
use function Thesis\Async\now;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ns;
use function Thesis\Time\toNs;

/**
 * @internal
 * @phpstan-type Addresses non-empty-list<non-empty-string>
 * @phpstan-type AddressLookup \Closure(callable(Addresses): void): Addresses
 */
final class TcpRace
{
    private const int RESOLUTION_DELAY = 50 * 1_000_000;
    private const int ATTEMPT_DELAY = 250 * 1_000_000;

    /**
     * @param non-empty-list<non-empty-string>|AddressLookup $source
     * @param callable(non-empty-string): (Socket|non-empty-string) $attempt
     * @return Socket|non-empty-string
     */
    public static function connect(array|\Closure $source, callable $attempt): Socket|string
    {
        $race = new self();

        try {
            return async(static function (Group $group) use ($race, $source, $attempt) {
                if ($source instanceof \Closure) {
                    $group->daemon(static function () use ($source, $race) {
                        $addresses = $source($race->add(...));
                        $race->resolved = true;
                        $race->add($addresses);
                    });
                } else {
                    $race->resolved = true;
                    $race->add($source);
                }

                return $race->run($group, $attempt);
            });
        } catch (\Throwable $error) {
            $race->winner?->close();

            throw $error;
        }
    }

    /**
     * @var Channel<null>
     */
    private readonly Channel $changed;

    /**
     * @var \SplQueue<non-empty-string>
     */
    private readonly \SplQueue $ipv4;

    /**
     * @var \SplQueue<non-empty-string>
     */
    private readonly \SplQueue $ipv6;

    /**
     * @var array<non-empty-string, true>
     */
    private array $seen = [];

    /**
     * @var list<non-empty-string>
     */
    private array $failures = [];

    private bool $resolved = false;

    private bool $preferIpv6 = true;

    private int $running = 0;

    private int $nextAttemptAt = 0;

    private ?Socket $winner = null;

    private function __construct()
    {
        // One pending wake-up is enough. A larger buffer only makes the scheduler recheck the queues.
        // @infection-ignore IncrementInteger
        $this->changed = new Channel(1);
        $this->ipv4 = new \SplQueue();
        $this->ipv6 = new \SplQueue();
    }

    /**
     * @param non-empty-list<non-empty-string> $addresses
     */
    private function add(array $addresses): void
    {
        $first = $this->seen === [];

        if ($first) {
            $this->preferIpv6 = !$this->resolved || str_contains($addresses[0], ':');
        }

        foreach ($addresses as $address) {
            if (!isset($this->seen[$address])) {
                // Only membership is read. isset() also finds false.
                // @infection-ignore TrueValue
                $this->seen[$address] = true;
                $queue = str_contains($address, ':') ? $this->ipv6 : $this->ipv4;
                $queue->enqueue($address);
            }
        }

        if ($this->running === 0 && ($this->resolved || !$this->ipv6->isEmpty())) {
            // Any deadline in the past starts the attempt immediately.
            // @infection-ignore DecrementInteger
            $this->nextAttemptAt = 0;
        } elseif ($first) {
            $this->nextAttemptAt = toNs(now()) + self::RESOLUTION_DELAY;
        }

        $this->changed->trySend(null);
    }

    /**
     * @param callable(non-empty-string): (Socket|non-empty-string) $attempt
     * @return Socket|non-empty-string
     */
    private function run(Group $group, callable $attempt): Socket|string
    {
        while (true) {
            if ($this->winner !== null) {
                return $this->winner;
            }

            if ($this->ipv4->isEmpty() && $this->ipv6->isEmpty()) {
                if ($this->resolved && $this->running === 0) {
                    $reason = implode('; ', $this->failures);
                    \assert($reason !== '');

                    return $reason;
                }

                $this->changed->receive();

                continue;
            }

            $remaining = $this->nextAttemptAt - toNs(now());

            if ($remaining > 0) {
                timeoutOr(ns($remaining), $this->changed->receive(...));

                continue;
            }

            $ipv6 = $this->ipv4->isEmpty() || ($this->preferIpv6 && !$this->ipv6->isEmpty());
            $ip = ($ipv6 ? $this->ipv6 : $this->ipv4)->dequeue();
            $this->preferIpv6 = !$ipv6;
            ++$this->running;
            $this->nextAttemptAt = toNs(now()) + self::ATTEMPT_DELAY;

            $group->daemon(function () use ($attempt, $ip) {
                $outcome = $attempt($ip);
                --$this->running;

                if ($outcome instanceof Socket) {
                    if ($this->winner === null) {
                        $this->winner = $outcome;
                    } else {
                        $outcome->close();
                    }
                } else {
                    $this->failures[] = $outcome;
                    // Any deadline in the past starts the next attempt immediately.
                    // @infection-ignore DecrementInteger
                    $this->nextAttemptAt = 0;
                }

                $this->changed->trySend(null);
            });
        }
    }
}
