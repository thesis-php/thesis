<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\TopicPartition;
use function Thesis\Async\shield;
use function Thesis\Kafka\Internal\stopDaemon;

/**
 * Not started, starting, reading, or closed. A failed setup leaves the consumer
 * not started, so the next {@see consume()} runs the setup again. A fatal error
 * of the fetch closes the consumer.
 *
 * @internal
 */
final class DirectConsumer implements Consumer
{
    /**
     * The setup runs as a daemon of the client's group, so a cancelled caller of {@see consume()}
     * only stops its own wait, and another caller waits for the same setup.
     *
     * @var ?Task<void>
     */
    private ?Task $setup = null;

    /**
     * Completes when the setup has started the fetch or {@see close()} has come, fails with the error
     * of the setup. Null when no setup runs.
     *
     * @var ?Deferred<null>
     */
    private ?Deferred $ready = null;

    /**
     * @var ?Task<void>
     */
    private ?Task $shutdown = null;

    private DirectConsumer\State $state = DirectConsumer\State::Idle;

    /**
     * @var array<string, non-negative-int>
     */
    private array $initial = [];

    /**
     * @param Group $group the group of the client: it runs the setup, the fetch and the shutdown
     * @param non-empty-list<non-empty-string> $topics
     * @param array<string, Consumer\Partition> $selection
     */
    public function __construct(
        private readonly Group $group,
        private readonly Cluster $cluster,
        private readonly AssignmentConsumer $consumer,
        private readonly OffsetLister $offsets,
        private readonly array $topics,
        private readonly array $selection,
        private readonly ContextLogger $logger,
        private readonly Buffer $buffer,
    ) {}

    /**
     * @return iterable<non-empty-list<Consumer\Record>>
     */
    #[\Override]
    public function consume(Consumer\ConsumeMode $mode = Consumer\ConsumeMode::Stream): iterable
    {
        if ($this->state === DirectConsumer\State::Idle) {
            $this->state = DirectConsumer\State::Starting;

            /** @var Deferred<null> */
            $ready = new Deferred();
            $this->ready = $ready;
            $this->setup = $this->group->daemon(
                fn() => $this->setup($ready),
                label: 'kafka consumer setup',
            );
        }

        $ready = $this->ready;

        if ($ready !== null) {
            try {
                $ready->await();
            } catch (Cancelled $cancelled) {
                throw $cancelled;
            } catch (\Throwable $exception) {
                if ($this->state !== DirectConsumer\State::Closed) {
                    throw $exception;
                }
            }

            // close() during the setup ends the callers that wait for it.
            if ($this->state === DirectConsumer\State::Closed) {
                return [];
            }
        }

        return $this->buffer->read($mode);
    }

    #[\Override]
    public function seek(TopicPartition $partition, int $offset): void
    {
        if ($this->state === DirectConsumer\State::Idle) {
            $this->checkPartition($partition);

            if ($this->state === DirectConsumer\State::Idle) {
                $this->initial[$partition->toKey()] = $offset;

                return;
            }
        }

        $this->ready?->await();

        if ($this->state === DirectConsumer\State::Closed) {
            throw new Exception\ConsumerClosed();
        }

        $this->consumer->seek($partition, $offset);
    }

    /**
     * @throws Exception
     */
    private function checkPartition(TopicPartition $partition): void
    {
        if (
            !\in_array($partition->topic, $this->topics, true)
            || ($this->selection !== [] && !isset($this->selection[$partition->toKey()]))
            || !isset($this->cluster->topic($partition->topic)->partitions[$partition->partition])
        ) {
            throw new Exception\UnknownPartition($partition->topic, $partition->partition);
        }
    }

    #[\Override]
    public function offsetForTime(TopicPartition $partition, \DateTimeImmutable $timestamp): ?int
    {
        if ($this->state === DirectConsumer\State::Closed) {
            throw new Exception\ConsumerClosed();
        }

        return $this->offsets->offsetForTime($partition, $timestamp);
    }

    #[\Override]
    public function commitRecords(array|Consumer\Record $records): void {}

    #[\Override]
    public function commitUncommitted(): void {}

    #[\Override]
    public function close(): void
    {
        try {
            if ($this->state !== DirectConsumer\State::Closed) {
                $this->state = DirectConsumer\State::Closed;
                $this->buffer->close();

                $ready = $this->ready;
                $this->ready = null;

                if ($ready !== null && !$ready->isDone) {
                    $ready->complete(null);
                }

                $this->shutdown = $this->group->daemon($this->shutdown(...), label: 'kafka consumer shutdown');
            }

            self::join($this->shutdown);
        } finally {
            $this->cluster->close();
        }
    }

    /**
     * Waits for the end of a daemon that never fails, also when the caller is cancelled.
     *
     * @param ?Task<void> $daemon
     */
    private static function join(?Task $daemon): void
    {
        shield(static function () use ($daemon) {
            try {
                $daemon?->await();
            } catch (TaskCancelled) {
                // The client's group was cancelled: it has stopped every daemon of the consumer.
            }
        });
    }

    /**
     * @param Deferred<null> $ready
     */
    private function setup(Deferred $ready): void
    {
        try {
            $this->start();
        } catch (Cancelled $cancelled) {
            // Only close() cancels the setup, and it completes $ready itself.
            throw $cancelled;
        } catch (\Throwable $exception) {
            // A failed setup is not fatal. A close() during the setup wins.
            if ($this->state === DirectConsumer\State::Starting) {
                $this->state = DirectConsumer\State::Idle;
                $this->ready = null;
                $ready->fail($exception);
            }

            return;
        }

        // close() came during the setup: its shutdown stops the fetch after the setup has ended.
        if ($this->state === DirectConsumer\State::Closed) {
            return;
        }

        $this->state = DirectConsumer\State::Running;
        $this->ready = null;
        $ready->complete(null);
    }

    /**
     * The fetch calls it from one of its loops, so the consumer stops in another
     * task: the stop of the fetch waits for every loop.
     */
    private function fail(\Throwable $error): void
    {
        if ($this->state !== DirectConsumer\State::Running) {
            return;
        }

        $this->state = DirectConsumer\State::Closed;
        $this->buffer->fail($error);
        $this->shutdown = $this->group->daemon($this->shutdown(...), label: 'kafka consumer shutdown');
    }

    /**
     * Throws only {@see Cancelled}.
     */
    private function shutdown(): void
    {
        stopDaemon($this->setup);
        $this->consumer->stop();
        $this->cluster->close();
    }

    /**
     * No caller limits the setup, so each step has the request timeout of the client.
     * Without it a broker that does not answer blocks the setup forever. close() ends each step at once.
     *
     * @throws Cancelled if close() cancels the setup
     * @throws Exception
     */
    private function start(): void
    {
        $metadata = $this->cluster->lookup($this->topics);

        /** @var TopicPartition\Map<non-negative-int> */
        $offsets = new TopicPartition\Map();
        $reset = [];

        foreach ($this->selection as $selected) {
            if (!isset($metadata->topics[$selected->topic]->partitions[$selected->partition])) {
                throw new Exception\UnknownPartition($selected->topic, $selected->partition);
            }
        }

        foreach ($this->topics as $topic) {
            $topicMetadata = $metadata->topics[$topic]
                ?? throw new Exception\UnknownTopic($topic);

            /** @var non-negative-int $partition */
            foreach ($topicMetadata->partitions as $partition => $_) {
                $tp = new TopicPartition($topic, $partition);
                $selected = $this->selection[$tp->toKey()] ?? null;

                if ($this->selection !== [] && $selected === null) {
                    continue;
                }

                $offset = $this->initial[$tp->toKey()] ?? $selected?->offset;

                if ($offset === null) {
                    $reset[] = $tp;
                } else {
                    $offsets[$tp] = $offset;
                }
            }
        }

        if ($reset !== []) {
            $offsets->addAll($this->offsets->list($reset, $metadata, retryTimeouts: false));
        }

        $this->consumer->start($offsets, buffer: $this->buffer, failed: $this->fail(...));
        $this->initial = [];

        // @infection-ignore-all
        $this->logger->debug('consumer started', [
            'topics' => $this->topics,
        ]);
    }
}
