<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Mutex;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\Coordinator;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Time\Duration;
use function Thesis\Kafka\Internal\locked;

/**
 * @internal
 */
final class TransactionManager
{
    private readonly Coordinator $coordinator;

    private readonly Mutex $registration;

    private ?Idempotency $identity = null;

    private bool $isStarted = false;

    private bool $offsetsAdded = false;

    private bool $renew = false;

    private null|Exception\FatalTransaction|Exception\AbortableTransaction $failure = null;

    /**
     * @var array<string, array<int, true>>
     */
    private array $registered = [];

    /**
     * @param non-empty-string $id
     */
    public function __construct(
        public readonly string $id,
        private readonly int $timeoutMs,
        private readonly Cluster $cluster,
        private readonly ContextLogger $logger,
        Duration $timeout,
    ) {
        $this->coordinator = new Coordinator($id, $cluster, $logger, $timeout, $timeout, transaction: true);
        $this->registration = new Mutex();
    }

    /**
     * @throws Exception
     */
    public function begin(): void
    {
        $this->check();

        if ($this->identity !== null && !$this->renew) {
            return;
        }

        try {
            // Pass the old identity when recovering a sequence gap. An unconditional init would fence a newer owner.
            $response = $this->coordinator->request(new Generated\InitProducerIdRequest(
                $this->id,
                $this->timeoutMs,
                $this->identity->producerId ?? -1,
                $this->identity->producerEpoch ?? -1,
                false,
                false,
            ));
            self::verify($response);
            $this->setIdentity($response->producerId, $response->producerEpoch);
            $this->renew = false;
        } catch (Exception\ProtocolError $exception) {
            throw $this->fail($exception, fatal: true);
        }
    }

    public function identity(): Idempotency
    {
        return $this->identity ?? throw new \LogicException('Missing transactional identity.');
    }

    /**
     * @param list<Generated\ProduceRequest\TopicProduceData> $topics
     * @throws Exception
     */
    public function register(array $topics): void
    {
        $this->check();

        if ($this->cluster->transactions->isV2Enabled) {
            // KIP-890. The leader registers partitions on Produce.
            $this->isStarted = true;

            return;
        }

        locked($this->registration, function () use ($topics): void {
            $this->check();
            $pending = [];

            foreach ($topics as $topic) {
                $indexes = [];

                foreach ($topic->partitionData as $partition) {
                    if (!isset($this->registered[$topic->name][$partition->index])) {
                        $indexes[] = $partition->index;
                    }
                }

                if ($indexes !== []) {
                    $pending[] = new Generated\AddPartitionsToTxnRequest\AddPartitionsToTxnTopic($topic->name, $indexes);
                }
            }

            if ($pending === []) {
                return;
            }

            $identity = $this->identity();
            $this->isStarted = true;
            self::verify($this->coordinator->request(new Generated\AddPartitionsToTxnRequest(
                [],
                $this->id,
                $identity->producerId,
                $identity->producerEpoch,
                $pending,
            )));

            foreach ($topics as $topic) {
                foreach ($topic->partitionData as $partition) {
                    $this->registered[$topic->name][$partition->index] = true;
                }
            }
        });
    }

    /**
     * @throws Exception
     */
    public function offsets(Generated\TxnOffsetCommitRequest $request, Coordinator $group): void
    {
        locked($this->registration, function () use ($request, $group): void {
            $this->check();
            $this->isStarted = true;

            if (!$this->cluster->transactions->isV2Enabled && !$this->offsetsAdded) {
                self::verify($this->coordinator->request(new Generated\AddOffsetsToTxnRequest(
                    $this->id,
                    $request->producerId,
                    $request->producerEpoch,
                    $request->groupId,
                )));
                $this->offsetsAdded = true;
            }

            self::verify($group->request($request));
        });
    }

    /**
     * @throws Exception
     */
    public function check(bool $abort = false): void
    {
        if ($this->failure !== null && (!$abort || $this->failure instanceof Exception\FatalTransaction)) {
            throw $this->failure;
        }
    }

    public bool $hasFatalError {
        get => $this->failure instanceof Exception\FatalTransaction;
    }

    public function fail(\Throwable $error, bool $fatal = false): Exception\AbortableTransaction|Exception\FatalTransaction
    {
        if ($this->failure instanceof Exception\FatalTransaction) {
            return $this->failure;
        }

        $errors = $error instanceof Exception\ProtocolError ? $error->errors : null;
        $code = $errors === null ? null : array_first($errors->errors)?->code();

        if ($errors?->has(ErrorCode::ProducerFenced, ErrorCode::InvalidProducerEpoch) === true) {
            $this->logger->warning('transactional producer fenced', ['exception' => $error]);

            return $this->failure = new Exception\ProducerFenced($this->id, $code, $error);
        }

        if ($fatal || $errors?->has(ErrorCode::TransactionalIDAuthorizationFailed, ErrorCode::InvalidProducerIDMapping, ErrorCode::InvalidTxnState) === true) {
            return $this->failure = new Exception\TransactionFailed($this->id, $code, $error);
        }

        return $this->failure ??= new Exception\AbortableTransaction($this->id, $code, $error);
    }

    /**
     * @throws Exception
     */
    public function end(bool $commit): void
    {
        $this->check(!$commit);
        $identity = $this->identity();
        $this->renew = $this->failure !== null;

        if ($this->isStarted) {
            try {
                $response = $this->coordinator->request(new Generated\EndTxnRequest(
                    $this->id,
                    $identity->producerId,
                    $identity->producerEpoch,
                    $commit,
                ));
                self::verify($response);

                if ($this->cluster->transactions->isV2Enabled) {
                    $this->setIdentity($response->producerId, $response->producerEpoch);
                    $this->renew = false;
                }
            } catch (\Throwable $exception) {
                // A lost commit response must never be followed by the opposite decision.
                $abortable = $commit
                    && $exception instanceof Exception\ProtocolError
                    && $exception->errors->has(ErrorCode::TransactionAbortable);
                $failure = $this->fail($exception, fatal: !$abortable);

                throw $exception instanceof Exception ? $failure : $exception;
            }
        }

        $this->failure = null;
        $this->registered = [];
        $this->offsetsAdded = false;
        $this->isStarted = false;
    }

    /**
     * @throws Exception
     */
    private function setIdentity(int $id, int $epoch): void
    {
        if ($id < 0 || $epoch < 0) {
            throw $this->fail(new Exception\UnexpectedValue('The broker returned an invalid transactional identity.'), fatal: true);
        }

        $this->identity = new Idempotency($id, $epoch);
    }

    /**
     * @throws Exception\ProtocolError
     */
    private static function verify(Generated\Response $response): void
    {
        $errors = Errors::for($response);

        if (!$errors->isEmpty) {
            throw new Exception\ProtocolError($errors);
        }
    }
}
