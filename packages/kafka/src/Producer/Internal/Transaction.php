<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Awaitable;
use Thesis\Async\Mutex;
use Thesis\Async\NonCopyable;
use Thesis\Kafka;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Producer;

/**
 * @internal
 */
final class Transaction implements Kafka\Transaction
{
    use NonCopyable;

    public private(set) bool $isFinished = false;

    private readonly Mutex $turn;

    private ?Consumer\Internal\GroupConsumer\TransactionOffsets $offsets = null;

    private ?Consumer\Internal\GroupConsumer $consumer = null;

    public function __construct(
        private readonly TransactionalProducer $owner,
        private readonly bool $managed,
    ) {
        $this->turn = new Mutex();
    }

    #[\Override]
    public function produce(array|Producer\Record $records): array|Awaitable
    {
        return $this->locked(fn() => $this->enqueue($records));
    }

    /**
     * @param non-empty-list<Producer\Record>|Producer\Record $records
     * @return ($records is non-empty-list<Producer\Record> ? non-empty-list<Awaitable<Producer\Produced>> : Awaitable<Producer\Produced>)
     * @throws Exception
     */
    private function enqueue(array|Producer\Record $records): array|Awaitable
    {
        try {
            return $this->owner->producer->produce($records);
        } catch (Exception $exception) {
            throw $this->owner->manager->fail($exception);
        }
    }

    #[\Override]
    public function produceSync(array|Producer\Record $records): array|Producer\Produced
    {
        return $this->locked(function () use ($records) {
            $results = $this->enqueue($records);
            $this->owner->producer->flush();

            return \is_array($results) ? array_map(static fn(Awaitable $result) => $result->await(), $results) : $results->await();
        });
    }

    #[\Override]
    public function flush(): void
    {
        $this->locked(function (): void {
            $this->owner->producer->flush();
            $this->owner->manager->check();
        });
    }

    #[\Override]
    public function sendOffsets(Consumer $consumer, array|Consumer\Record $records): void
    {
        $this->locked(function () use ($consumer, $records): void {
            if (!$consumer instanceof Consumer\Internal\GroupConsumer) {
                throw new Exception\InvalidConfiguration('Transactional offsets require a group consumer.');
            }

            if ($this->consumer !== null && $this->consumer !== $consumer) {
                throw new Exception\InvalidConfiguration('A transaction can include offsets of only one group consumer.');
            }

            $records = \is_array($records) ? $records : [$records];

            try {
                $this->offsets ??= $consumer->transaction($records[0]);
                $this->consumer = $consumer;
                $this->offsets->send($this->owner->manager, $consumer, $records);
            } catch (Exception\InvalidConfiguration $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                $failure = $this->owner->manager->fail($exception);

                throw $exception instanceof Exception ? $failure : $exception;
            }
        });
    }

    #[\Override]
    public function commit(): void
    {
        $this->manual();
        $this->finish(true);
    }

    #[\Override]
    public function abort(): void
    {
        $this->manual();
        $this->finish(false);
    }

    /**
     * @throws Exception
     */
    public function finish(bool $commit): void
    {
        $this->locked(function () use ($commit): void {
            $this->owner->producer->flush();

            try {
                if ($commit && $this->consumer !== null) {
                    $this->owner->manager->check();

                    try {
                        $this->offsets?->confirm($this->consumer);
                    } catch (Exception $exception) {
                        throw $this->owner->manager->fail($exception);
                    }
                }

                $this->owner->manager->end($commit);
                $this->isFinished = true;
                $this->owner->releaseTransaction($this);
            } finally {
                if ($this->isFinished || $this->owner->manager->hasFatalError) {
                    $this->release($this->isFinished && $commit);
                }
            }
        }, abort: !$commit);
    }

    public function release(bool $commit): void
    {
        $this->offsets?->finish($commit);
        $this->offsets = null;
        $this->consumer = null;
    }

    /**
     * @throws Exception\InvalidTransactionState
     */
    private function manual(): void
    {
        if ($this->managed) {
            throw new Exception\InvalidTransactionState('Only transactional() can end its transaction.');
        }
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @param-immediately-invoked-callable $fn
     * @return T
     * @throws \Throwable
     */
    private function locked(callable $fn, bool $abort = false): mixed
    {
        // synchronized() allows re-entry. A partitioner must not end the transaction during produce().
        $lock = $this->turn->acquire();

        try {
            if ($this->isFinished) {
                throw new Exception\InvalidTransactionState('The transaction has ended.');
            }

            $this->owner->manager->check($abort);

            return $fn();
        } finally {
            $lock->release();
        }
    }
}
