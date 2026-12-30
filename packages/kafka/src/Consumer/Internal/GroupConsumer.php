<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\Coordinator;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\TopicPartition;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Kafka\Internal\stopDaemon;
use function Thesis\Time\ns;
use function Thesis\Time\toNs;

/**
 * The group loop (join, sync, a {@see GroupConsumer\GroupSession} per generation), the autocommit
 * and the shutdown run as daemons of the client's group. close() and a fatal error start the shutdown:
 * it stops the loop, commits, leaves the group and closes the connections in a task that nobody cancels,
 * so its requests can run when the caller of close() is cancelled.
 *
 * @internal
 */
final class GroupConsumer implements Consumer
{
    /**
     * The membership of the generation currently running. The next join compares it
     * with the new one to log the change of the assignment.
     */
    private ?GroupConsumer\Membership $membership = null;

    /**
     * @var ?Task<void>
     */
    private ?Task $loop = null;

    /**
     * @var ?Task<never>
     */
    private ?Task $autocommitter = null;

    /**
     * @var ?Task<void>
     */
    private ?Task $shutdown = null;

    /**
     * The tasks of the commits of the user that run now. close() cancels them.
     *
     * @var array<int, Task<void>>
     */
    private array $commits = [];

    /**
     * A fatal error has closed the consumer: the shutdown commits nothing.
     */
    private bool $isFailed = false;

    private GroupConsumer\ConsumerState $state = GroupConsumer\ConsumerState::Idle;

    private readonly Buffer $buffer;

    private ?GroupConsumer\GroupSession $session = null;

    public function liveSession(): ?GroupConsumer\GroupSession
    {
        return $this->state === GroupConsumer\ConsumerState::Running && $this->session?->isLive === true ? $this->session : null;
    }

    /**
     * @throws Exception
     */
    public function transaction(Consumer\Record $first): GroupConsumer\TransactionOffsets
    {
        if ($this->group->autocommit) {
            throw new Exception\InvalidConfiguration('Transactional offsets require autocommit to be off.');
        }

        $session = $this->liveSession();

        if ($session === null || $this->membership === null) {
            throw new Exception\CommitRejected([$first->toTopicPartition()]);
        }

        return $this->committer->transaction($session, $this->membership);
    }

    /**
     * @param Group $clientGroup the group of the client: it runs the background work of the consumer
     */
    public function __construct(
        private readonly Group $clientGroup,
        private readonly Cluster $cluster,
        private readonly Duration $requestTimeout,
        private readonly ContextLogger $logger,
        private readonly AssignmentConsumer $consumer,
        Consumer\Config $config,
        private readonly Consumer\GroupConfig $group,
        private readonly Coordinator $coordinator,
        private readonly GroupConsumer\JoinController $joinController,
        private readonly GroupConsumer\OffsetResolver $offsets,
        private readonly GroupConsumer\OffsetCommitter $committer,
    ) {
        $this->buffer = new Buffer($config->prefetchBufferSize, $config->pollTimeout);
    }

    /**
     * @return iterable<non-empty-list<Consumer\Record>>
     */
    #[\Override]
    public function consume(Consumer\ConsumeMode $mode = Consumer\ConsumeMode::Stream): iterable
    {
        if ($this->state === GroupConsumer\ConsumerState::Idle) {
            $this->state = GroupConsumer\ConsumerState::Running;
            $this->loop = $this->clientGroup->daemon($this->run(...), label: 'kafka consumer group');

            if ($this->group->autocommit) {
                $this->autocommitter = $this->clientGroup->daemon(
                    $this->autocommitPeriodically(...),
                    label: 'kafka consumer autocommit',
                );
            }
        }

        return $this->buffer->read($mode, $this->committer->delivered(...), $this->committer->processed(...));
    }

    #[\Override]
    public function seek(TopicPartition $partition, int $offset): void
    {
        if ($this->state === GroupConsumer\ConsumerState::Closed) {
            throw new Exception\ConsumerClosed();
        }

        $this->consumer->seek($partition, $offset);
        $this->committer->forgetDelivery($partition);
    }

    #[\Override]
    public function offsetForTime(TopicPartition $partition, \DateTimeImmutable $timestamp): ?int
    {
        if ($this->state === GroupConsumer\ConsumerState::Closed) {
            throw new Exception\ConsumerClosed();
        }

        return $this->consumer->offsetForTime($partition, $timestamp);
    }

    #[\Override]
    public function commitRecords(array|Consumer\Record $records): void
    {
        if (!\is_array($records)) {
            $records = [$records];
        }

        $this->commit(fn() => $this->committer->commitRecords($records));
    }

    #[\Override]
    public function commitUncommitted(): void
    {
        $this->commit($this->committer->commitDelivered(...));
    }

    #[\Override]
    public function close(): void
    {
        try {
            if ($this->state !== GroupConsumer\ConsumerState::Closed) {
                // @infection-ignore-all
                $this->logger->info('consumer closing');

                $this->state = GroupConsumer\ConsumerState::Closed;
                $this->buffer->close();

                foreach ($this->commits as $commit) {
                    $commit->cancel();
                }

                $this->startShutdown();
            }

            // After a fatal error the shutdown may still leave the group.
            $shutdown = $this->shutdown;

            shield(static function () use ($shutdown) {
                try {
                    $shutdown?->await();
                } catch (TaskCancelled) {
                    // The client's group was cancelled: it has stopped every daemon of the consumer.
                }
            });
        } finally {
            $this->cluster->close();
        }
    }

    /**
     * Joins the group and runs a generation, again after each rebalance, until close() cancels it
     * or an error closes the consumer. Throws only {@see Cancelled}.
     */
    private function run(): void
    {
        try {
            $this->runGenerations();
        } catch (Cancelled $cancelled) {
            // close() stops the loop this way.
            throw $cancelled;
        } catch (\Throwable $exception) {
            // An error after close() is a result of the close. Every other error is fatal.
            if ($this->state === GroupConsumer\ConsumerState::Running) {
                $this->fail($exception);
            }
        }
    }

    /**
     * Runs the generations one after another. Only close(), which cancels the loop, or an error ends it.
     *
     * @throws Cancelled if close() cancels the loop
     * @throws Exception
     */
    private function runGenerations(): never
    {
        while (true) {
            $membership = $this->joinController->join($this->membership);

            if ($this->membership !== null) {
                $before = [];

                foreach ($this->membership->assignments as $tp) {
                    $before[(string) $tp] = $tp;
                }

                $after = [];

                foreach ($membership->assignments as $tp) {
                    $after[(string) $tp] = $tp;
                }

                $revoked = array_values(array_diff_key($before, $after));
                $assigned = array_values(array_diff_key($after, $before));

                if ($revoked !== [] || $assigned !== []) {
                    // @infection-ignore-all
                    $this->logger->info('assignment changed', [
                        'revoked' => array_map(\strval(...), $revoked),
                        'assigned' => array_map(\strval(...), $assigned),
                    ]);
                }
            }

            $this->membership = $membership;
            $this->committer->assign($membership);

            $session = $this->session = new GroupConsumer\GroupSession(
                clientGroup: $this->clientGroup,
                cluster: $this->cluster,
                consumer: $this->consumer,
                coordinator: $this->coordinator,
                offsets: $this->offsets,
                group: $this->group,
                membership: $membership,
                logger: $this->logger,
            );

            // Blocks for the whole generation, returns here to rejoin on rebalance.
            $session->run($this->buffer);

            // Commit the processed position before rejoining. Without this, a
            // rebalance re-delivers everything processed since the last periodic
            // commit. The shutdown commits on its own, after the loop.
            if ($this->group->autocommit) {
                $this->autocommit();
            }
        }
    }

    /**
     * The loop calls it, so the shutdown, which waits for the loop, runs in another task.
     */
    private function fail(\Throwable $error): void
    {
        // @infection-ignore-all
        $this->logger->error('consumer stopped by an error', ['exception' => $error]);

        $this->state = GroupConsumer\ConsumerState::Closed;
        $this->isFailed = true;
        $this->autocommitter?->cancel();
        $this->buffer->fail($error);
        $this->startShutdown();
    }

    private function startShutdown(): void
    {
        $this->shutdown = $this->clientGroup->daemon($this->shutdown(...), label: 'kafka consumer shutdown');
    }

    /**
     * Stops the loop and the autocommit, commits what the user has processed (not after a fatal error),
     * leaves the group and closes the connections. Each graceful step has {@see closeTimeout()}.
     * Throws only {@see Cancelled}.
     */
    private function shutdown(): void
    {
        $this->autocommitter?->cancel();
        stopDaemon($this->loop);
        stopDaemon($this->autocommitter);

        try {
            if (!$this->isFailed && $this->group->autocommit) {
                $this->autocommit($this->closeTimeout());
            }

            $this->leaveGroup();
        } finally {
            $this->cluster->close();
        }
    }

    /**
     * Throws only {@see Cancelled}.
     */
    private function autocommitPeriodically(): never
    {
        while (true) {
            delay($this->group->autocommitInterval);
            $this->autocommit();
        }
    }

    /**
     * Proactively leave the group so the coordinator rebalances the remaining
     * members immediately instead of waiting out our session timeout. Best
     * effort: a failed leave only costs that wait, so it never blocks close().
     * The cluster connection is still open: the shutdown closes it after the leave.
     * Static members keep their slot across restarts and don't leave.
     *
     * The leave has {@see closeTimeout()}.
     */
    private function leaveGroup(): void
    {
        $memberId = $this->joinController->memberId;

        if ($memberId === '' || $this->group->groupInstanceId !== null) {
            return;
        }

        try {
            $response = timeout($this->closeTimeout(), fn() => $this->coordinator->request(
                new Generated\LeaveGroupRequest(
                    groupId: $this->group->groupId,
                    memberId: $memberId, // v0-2
                    members: [            // v3+
                        new Generated\LeaveGroupRequest\MemberIdentity(
                            memberId: $memberId,
                            groupInstanceId: null,
                            reason: 'consumer closed',
                        ),
                    ],
                ),
            ));

            $errors = Errors::for($response);

            if (!$errors->isEmpty) {
                throw new Exception\ProtocolError($errors);
            }
        } catch (Exception|TimedOut $exception) {
            // @infection-ignore-all
            $this->logger->warning('leave group failed', ['exception' => $exception]);
        }
    }

    /**
     * The request timeout, but not more than the session timeout: after the
     * session timeout the coordinator removes the member anyway.
     */
    private function closeTimeout(): Duration
    {
        return ns(min(toNs($this->requestTimeout), toNs($this->group->sessionTimeout)));
    }

    /**
     * A commit of the user. It runs in a task of its own, so close() stops it without the caller.
     *
     * @param \Closure(): void $commit
     * @throws Exception
     */
    private function commit(\Closure $commit): void
    {
        if ($this->state === GroupConsumer\ConsumerState::Closed) {
            throw new Exception\ConsumerClosed();
        }

        try {
            async(function (Group $group) use ($commit) {
                $task = $group->task(static fn() => $commit());
                $id = spl_object_id($task);
                $this->commits[$id] = $task;

                try {
                    $task->await();
                } finally {
                    unset($this->commits[$id]);
                }
            });
        } catch (TaskCancelled $exception) {
            // Only close() cancels the task of a commit.
            throw new Exception\ConsumerClosed(previous: $exception);
        }
    }

    /**
     * A commit that the consumer makes on its own. It commits only what the
     * user has processed. A failure does not reach the user.
     *
     * @param ?Duration $limit the time limit of the whole commit, none if null
     */
    private function autocommit(?Duration $limit = null): void
    {
        try {
            if ($limit === null) {
                $this->committer->commitProcessed();
            } else {
                timeout($limit, $this->committer->commitProcessed(...));
            }
        } catch (Exception|TimedOut $exception) {
            // @infection-ignore-all
            $this->logger->warning('autocommit failed', ['exception' => $exception]);
        }
    }
}
