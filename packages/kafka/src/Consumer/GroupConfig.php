<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer;

use Time\Duration;
use function Thesis\Time\sec;

/**
 * @api
 */
final readonly class GroupConfig
{
    public Duration $sessionTimeout;

    public Duration $heartbeatInterval;

    public Duration $autocommitInterval;

    public Duration $rebalanceTimeout;

    /**
     * @var non-empty-list<ClassicGroupBalancer>
     */
    public array $balancers;

    /**
     * @param non-empty-string $groupId
     * @param ?non-empty-string $groupInstanceId
     * @param ?Duration $sessionTimeout how long the coordinator keeps a member that sends no heartbeat, 45 s if null
     * @param ?Duration $heartbeatInterval the pause between two heartbeats, 3 s if null
     * @param ?Duration $autocommitInterval the pause between two commits of $autocommit, 5 s if null
     * @param ?Duration $rebalanceTimeout how long the coordinator waits for the members to join at a rebalance,
     *     10 s if null
     * @param list<ClassicGroupBalancer> $balancers
     */
    public function __construct(
        public string $groupId,
        public ?string $groupInstanceId = null,
        ?Duration $sessionTimeout = null,
        ?Duration $heartbeatInterval = null,
        ?Duration $autocommitInterval = null,
        ?Duration $rebalanceTimeout = null,
        public bool $autocommit = false,
        array $balancers = [],
    ) {
        $this->sessionTimeout = $sessionTimeout ?? sec(45);
        $this->heartbeatInterval = $heartbeatInterval ?? sec(3);
        $this->autocommitInterval = $autocommitInterval ?? sec(5);
        $this->rebalanceTimeout = $rebalanceTimeout ?? sec(10);

        if ($balancers === []) {
            $balancers = [
                new GroupBalancer\RangeGroupBalancer(),
                new GroupBalancer\RoundRobinGroupBalancer(),
            ];
        }

        $this->balancers = $balancers;
    }
}
