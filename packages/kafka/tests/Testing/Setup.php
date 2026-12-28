<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Config\SASLConfig;
use Thesis\Net\ClientTls;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

/**
 * Settings of one test run. Create it with {@see Kafka::connect()}.
 *
 * @internal
 */
final readonly class Setup
{
    private Duration $timeout;

    /**
     * @param non-empty-list<non-empty-string> $seeds
     * @param ?Duration $timeout the time limit of the whole scenario, 60 s if null
     */
    public function __construct(
        private array $seeds,
        private ?SASLConfig $sasl = null,
        private ?ClientTls $tls = null,
        ?Duration $timeout = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        $this->timeout = $timeout ?? sec(60);
    }

    public function tls(ClientTls $tls): self
    {
        return clone($this, ['tls' => $tls]);
    }

    public function sasl(SASLConfig $sasl): self
    {
        return clone($this, ['sasl' => $sasl]);
    }

    /**
     * Sets the time limit of the whole scenario.
     */
    public function timeout(Duration $timeout): self
    {
        return clone($this, ['timeout' => $timeout]);
    }

    /**
     * Sets the logger of the clients that the kit creates.
     */
    public function logger(LoggerInterface $logger): self
    {
        return clone($this, ['logger' => $logger]);
    }

    /**
     * Runs the scenario in an `async()` group of its own and releases everything it got from the kit.
     *
     * The clients of the kit, the proxies and the broken peers run their daemons in this group, so they work
     * during the cleanup and end with the run. The client of the run starts within the time limit of the scenario:
     * a failed start leaves this method as the failure of the scenario. The scenario runs in a task of the group
     * and gets the group of this task for the tasks it starts: they end with the scenario.
     * When the time limit ends, the scenario is cancelled and this method throws {@see ScenarioTimedOut}.
     * Any other exception of the scenario leaves this method unchanged. A failed cleanup throws
     * {@see CleanupFailed} only when the scenario has passed.
     *
     * @param \Closure(Kafka, Group): void $scenario
     * @throws \Throwable
     */
    public function test(\Closure $scenario): void
    {
        $timeout = $this->timeout;
        $config = new Config(seeds: $this->seeds, tls: $this->tls, sasl: $this->sasl);
        $logger = $this->logger;

        async(static function (Group $group) use ($scenario, $timeout, $config, $logger): void {
            $client = new Client($config, $logger);
            $resources = new Resources($client);
            $kafka = new Kafka($client, $group, $config, $resources, $logger);
            $failure = null;

            try {
                timeout($timeout, static function (Group $tasks) use ($client, $group, $kafka, $scenario): void {
                    $client->start($group);
                    $scenario($kafka, $tasks);
                });
            } catch (TimedOut $timedOut) {
                // A time limit inside the scenario is a failure of the scenario.
                $failure = $timedOut->timeout === $timeout ? new ScenarioTimedOut($timeout, $timedOut) : $timedOut;
            } catch (\Throwable $exception) {
                $failure = $exception;
            }

            $errors = shield($resources->release(...));

            // A failure of the scenario is more important than a failure of the cleanup.
            if ($failure !== null) {
                throw $failure;
            }

            if ($errors !== []) {
                throw new CleanupFailed($errors);
            }
        }, label: 'kafka test run');
    }
}
