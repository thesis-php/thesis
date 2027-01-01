<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Group;
use Thesis\Async\Mutex;
use Thesis\Async\NonCopyable;
use Thesis\Kafka;
use Thesis\Kafka\Exception;
use Thesis\Suppressed;
use function Thesis\Async\shield;
use function Thesis\Kafka\Internal\locked;

/**
 * @internal
 */
final class TransactionalProducer implements Kafka\TransactionalProducer
{
    use NonCopyable;

    private ?Transaction $current = null;

    private bool $isClosed = false;

    private readonly Mutex $turn;

    public function __construct(
        private readonly Group $group,
        public readonly AsyncProducer $producer,
        public readonly TransactionManager $manager,
    ) {
        $this->turn = new Mutex();
    }

    #[\Override]
    public function beginTransaction(): Kafka\Transaction
    {
        return $this->begin(false);
    }

    #[\Override]
    public function transactional(callable $fn): mixed
    {
        $transaction = $this->begin(true);

        try {
            $result = $fn($transaction);
            $transaction->finish(true);

            return $result;
        } catch (\Throwable $exception) {
            if (!$transaction->isFinished && !$this->manager->hasFatalError) {
                try {
                    $this->abort($transaction);
                } catch (\Throwable $cleanup) {
                    Suppressed::add($exception, $cleanup);
                }
            }

            throw $exception;
        }
    }

    #[\Override]
    public function close(): void
    {
        locked($this->turn, function (): void {
            $this->isClosed = true;

            try {
                if ($this->current !== null && !$this->current->isFinished && !$this->manager->hasFatalError) {
                    $this->abort($this->current);
                }
            } catch (Exception\FatalTransaction|Exception\InvalidTransactionState) {
                // Fenced while aborting, or another caller already ended it. The sender still closes.
            } finally {
                $this->current?->release(false);
                $this->current = null;
                $this->producer->close();
            }
        });
    }

    public function releaseTransaction(Transaction $transaction): void
    {
        if ($transaction === $this->current) {
            $this->current = null;
        }
    }

    /**
     * @throws Exception
     */
    private function begin(bool $managed): Transaction
    {
        return locked($this->turn, function () use ($managed): Transaction {
            if ($this->isClosed) {
                throw new Exception\ProducerClosed();
            }

            $this->manager->check(true);

            if ($this->current !== null && !$this->current->isFinished) {
                throw new Exception\InvalidTransactionState('A transaction is already open.');
            }

            $this->manager->begin();

            return $this->current = new Transaction($this, $managed);
        });
    }

    /**
     * @throws Exception
     */
    private function abort(Transaction $transaction): void
    {
        // The cancelled caller cannot start the child tasks used by coordinator requests.
        $cleanup = $this->group->daemon(static function () use ($transaction): ?\Throwable {
            try {
                $transaction->finish(false);

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            }
        }, label: 'kafka abort transaction');
        $error = shield($cleanup->await(...));

        if ($error !== null) {
            throw $error;
        }
    }
}
