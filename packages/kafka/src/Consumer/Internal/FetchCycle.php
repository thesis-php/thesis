<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\NetworkException;
use Thesis\Kafka\Protocol\Error;
use Thesis\Kafka\TopicPartition;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Kafka\Internal\backoff;
use function Thesis\Kafka\Internal\stopDaemon;

/**
 * The fetch of one assignment: a {@see Fetcher} per leader and one recovery loop.
 *
 * A fetcher gives a partition that it cannot read to the recovery. The
 * recovery waits, refreshes the metadata, resets the offset when it is out
 * of range, and gives the partition to the fetcher of its current leader.
 * The position stays the same, so no record is lost or read twice.
 *
 * An error that cannot be fixed stops every loop and goes to the owner of
 * the cycle.
 *
 * @internal
 */
final class FetchCycle
{
    /**
     * @var array<non-negative-int, array{fetcher: Fetcher, task: Task<void>}>
     */
    private array $fetchers = [];

    /**
     * The daemons of the fetchers and of the recovery that run now.
     *
     * @var array<int, Task<void>>
     */
    private array $loops = [];

    private int $nextLoop = 0;

    /**
     * After {@see stop()} or {@see fail()} no loop starts, and a loop ends quietly at its next error.
     */
    public private(set) bool $isStopped = false;

    /**
     * Wakes the recovery when a partition starts to wait.
     *
     * @var ?Deferred<null>
     */
    private ?Deferred $wake = null;

    /**
     * @param Group $group the group of the client: it runs the loops
     * @param Duration $requestTimeout the request timeout of the client
     * @param \Closure(\Throwable): void $failed gets the error that stopped the cycle, in the task of a loop
     */
    public function __construct(
        private readonly Group $group,
        private readonly Cluster $cluster,
        private readonly SubscriptionState $subscription,
        private readonly OffsetLister $offsets,
        private readonly Protocol\RecordBatch $batch,
        private readonly Consumer\Config $config,
        private readonly Duration $requestTimeout,
        private readonly Buffer $buffer,
        private readonly \Closure $failed,
        private readonly ContextLogger $logger,
    ) {}

    /**
     * Tells whether a new attempt can fix the error. A request that ran out of time is a {@see NetworkException}.
     */
    public static function isRetriable(\Throwable $exception): bool
    {
        return $exception instanceof NetworkException
            || $exception instanceof Exception\UnknownBroker
            || ($exception instanceof Exception\ProtocolError && array_all(
                $exception->errors->errors,
                static fn(Error $error) => $error->code()->isRetriable(),
            ));
    }

    public function start(): void
    {
        foreach ($this->subscription->leaders() as $leaderId) {
            $this->startFetcher($leaderId);
        }

        $this->startLoop($this->recover(...));
    }

    /**
     * @param non-negative-int $offset
     * @throws Exception\UnknownPartition
     */
    public function seek(TopicPartition $partition, int $offset): void
    {
        $leader = $this->subscription->seek($partition, $offset);

        if ($leader === null) {
            $this->wakeRecovery();

            return;
        }

        if (isset($this->fetchers[$leader]) && $this->fetchers[$leader]['fetcher']->isFetching) {
            // Cancel even if the request has not reached the socket yet. The broker may hold an
            // already written Fetch for maxWait, so send the new one on a fresh connection.
            $this->fetchers[$leader]['task']->cancel();
            $this->cluster->closeFetch($leader);
            unset($this->fetchers[$leader]);
        }

        $this->startFetcher($leader);
    }

    /**
     * The partition waits for a new attempt.
     */
    public function retry(TopicPartition $tp): void
    {
        $this->subscription->release($tp);
        $this->wakeRecovery();
    }

    /**
     * The position of the partition is out of range. It waits for a reset.
     */
    public function reset(TopicPartition $tp): void
    {
        $this->subscription->release($tp, reset: true);
        $this->wakeRecovery();
    }

    /**
     * Stops every loop. The owner of the cycle gets the error. A loop calls it, so it does not wait
     * for the loops: the owner stops the cycle with {@see stop()} from another task.
     */
    public function fail(\Throwable $error): void
    {
        if ($this->isStopped) {
            return;
        }

        // @infection-ignore-all
        $this->logger->error('fetch stopped by an error', [
            'exception' => $error,
        ]);

        $this->isStopped = true;
        ($this->failed)($error);

        foreach ($this->loops as $loop) {
            $loop->cancel();
        }
    }

    /**
     * Stops every loop and waits until they end, also when the caller is cancelled: a loop ends at once,
     * its cleanup does not wait for the network. Not for a loop of this cycle: it would wait for itself.
     */
    public function stop(): void
    {
        $this->isStopped = true;

        // No loop starts after the stop, so this list is complete.
        $loops = $this->loops;

        foreach ($loops as $loop) {
            $loop->cancel();
        }

        shield(static function () use ($loops) {
            foreach ($loops as $loop) {
                stopDaemon($loop);
            }
        });
    }

    private function wakeRecovery(): void
    {
        $wake = $this->wake;
        $this->wake = null;
        $wake?->complete(null);
    }

    /**
     * @param non-negative-int $leaderId
     */
    private function startFetcher(int $leaderId): void
    {
        // A running fetcher reads the partitions of its leader again before each request.
        if ($this->isStopped || isset($this->fetchers[$leaderId])) {
            return;
        }

        $fetcher = new Fetcher(
            leaderId: $leaderId,
            cluster: $this->cluster,
            subscription: $this->subscription,
            cycle: $this,
            batch: $this->batch,
            config: $this->config,
            requestTimeout: $this->requestTimeout,
            buffer: $this->buffer,
            // @infection-ignore-all
            logger: $this->logger->with([
                'component' => 'consumer.fetcher',
                'nodeId' => $leaderId,
            ]),
        );

        $task = $this->startLoop(function () use ($fetcher, $leaderId) {
            try {
                $fetcher->run();
            } finally {
                if (($this->fetchers[$leaderId]['fetcher'] ?? null) === $fetcher) {
                    unset($this->fetchers[$leaderId]);
                }
            }
        });
        $this->fetchers[$leaderId] = ['fetcher' => $fetcher, 'task' => $task];
    }

    /**
     * Starts a loop as a daemon of the client's group. A loop throws only {@see Cancelled}.
     *
     * @param \Closure(): void $loop
     * @return Task<void>
     */
    private function startLoop(\Closure $loop): Task
    {
        $id = $this->nextLoop++;

        return $this->loops[$id] = $this->group->daemon(function () use ($loop, $id) {
            try {
                $loop();
            } finally {
                unset($this->loops[$id]);
            }
        }, label: 'kafka consumer fetch');
    }

    /**
     * Throws only {@see Cancelled}: an error that cannot be fixed stops the cycle.
     */
    private function recover(): void
    {
        try {
            $this->recoverWaiting();
        } catch (Cancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $exception) {
            $this->fail($exception);
        }
    }

    /**
     * Serves the waiting partitions until the cycle stops it.
     *
     * @throws Cancelled if the cycle stops
     * @throws Exception an error that cannot be fixed
     */
    private function recoverWaiting(): never
    {
        $attempt = 0;

        while (true) {
            if ($this->subscription->waiting() === []) {
                $attempt = 0;
                /** @var Deferred<null> */
                $wake = new Deferred();
                $this->wake = $wake;
                $wake->await();

                continue;
            }

            ++$attempt;

            // A pause before each attempt, so no error makes a loop of requests.
            delay(backoff($attempt));

            try {
                $this->resolve();
            } catch (Cancelled $cancelled) {
                throw $cancelled;
            } catch (\Throwable $exception) {
                if ($this->isStopped || !self::isRetriable($exception)) {
                    throw $exception;
                }

                // @infection-ignore-all
                $this->logger->warning('fetch recovery failed, retrying', [
                    'attempt' => $attempt,
                    'exception' => $exception,
                ]);
            }
        }
    }

    /**
     * Gives each waiting partition to the fetcher of its current leader.
     * A partition without a leader waits for the next attempt.
     *
     * @throws Cancelled if the cycle stops
     * @throws Exception
     */
    private function resolve(): void
    {
        $metadata = $this->cluster->refreshMetadata($this->subscription->topics, $this->requestTimeout);

        /** @var list<TopicPartition> */
        $lost = [];

        /** @var list<TopicPartition> */
        $resets = [];

        foreach ($this->subscription->waiting() as $tp) {
            $leader = $metadata->topics[$tp->topic]->partitions[$tp->partition]->leader ?? -1;

            if ($leader < 0) {
                $lost[] = $tp;
            } elseif ($this->subscription->resetting($tp)) {
                $resets[] = $tp;
            } else {
                $this->subscription->follow($tp, $leader);
                $this->startFetcher($leader);
            }
        }

        if ($lost !== []) {
            // @infection-ignore-all
            $this->logger->warning('partitions wait for a leader', [
                'partitions' => array_map(\strval(...), $lost),
            ]);
        }

        if ($resets === []) {
            return;
        }

        // A request that runs out of time comes back here as a failed attempt.
        // So the next attempt has a pause and new metadata, and serves the other waiting partitions too.
        $offsets = $this->offsets->list($resets, $metadata, retryTimeouts: false);

        foreach ($resets as $tp) {
            // A seek during ListOffsets supersedes this reset.
            if (!$this->subscription->resetting($tp)) {
                continue;
            }

            $leader = $metadata->topics[$tp->topic]->partitions[$tp->partition]->leader ?? -1;
            \assert($leader >= 0);

            $this->subscription->advance($tp, $offsets[$tp]);
            $this->subscription->follow($tp, $leader);
            $this->startFetcher($leader);

            // @infection-ignore-all
            $this->logger->info('offset reset', [
                'topic' => $tp->topic,
                'partition' => $tp->partition,
                'offset' => $offsets[$tp],
                'reset' => $this->config->autoOffsetReset->name,
            ]);
        }
    }
}
