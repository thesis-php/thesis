<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\GroupConsumer;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Consumer\Internal\AssignmentConsumer;
use Thesis\Kafka\Consumer\Internal\Buffer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\TopicPartition;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Kafka\Internal\stopDaemon;

/**
 * The lifetime of a single group generation: resolve the start offsets for the
 * assigned partitions, drive the fetch core, and heartbeat the coordinator to
 * keep the membership alive. It ends when the coordinator asks for a rebalance
 * (surfaced through a heartbeat error) or when the consumer is closed.
 *
 * The fetch puts its batches straight into the buffer of the group consumer.
 * When the heartbeat stops — for any reason — the generation ends: the fetch
 * stops, and control goes back to the join/rebalance driver. A fatal error of
 * the fetch ends the generation too.
 *
 * @internal
 */
final class GroupSession
{
    /**
     * Whether the generation of this session still runs. A batch of an ended
     * generation must not reach the user: its partition can belong to another
     * member now, and the owner fetches it again from the committed offset.
     */
    public private(set) bool $isLive = true;

    /**
     * Completes when the heartbeat hears of a rebalance. Fails with the error of the heartbeat
     * or with the fatal error of the fetch.
     *
     * @var Deferred<null>
     */
    private readonly Deferred $ended;

    /**
     * @param Group $clientGroup the group of the client: it runs the heartbeat
     */
    public function __construct(
        private readonly Group $clientGroup,
        private readonly AssignmentConsumer $consumer,
        private readonly Coordinator $coordinator,
        private readonly OffsetResolver $offsets,
        private readonly Consumer\GroupConfig $group,
        private readonly Membership $membership,
        private readonly ContextLogger $logger,
    ) {
        $this->ended = new Deferred();
    }

    /**
     * Runs the generation until the heartbeat hears of a rebalance. close() cancels the task of the caller.
     *
     * @param Buffer<Delivery> $buffer
     * @throws Exception the error of the heartbeat or of the fetch, or of the start of the generation
     */
    public function run(Buffer $buffer): void
    {
        $offsets = $this->offsets->resolve($this->membership->assignments);

        // @infection-ignore-all
        $this->logger->info('group started', [
            'generationId' => $this->membership->generationId,
            'memberId' => $this->membership->memberId,
            'offsets' => array_map(
                static fn(TopicPartition $tp) => [(string) $tp => $offsets[$tp]],
                $this->membership->assignments,
            ),
        ]);

        $heartbeat = $this->clientGroup->daemon($this->heartbeat(...), label: 'kafka consumer heartbeat');

        try {
            if (\count($offsets) > 0) {
                $this->consumer->start(
                    assignments: $offsets,
                    // A full buffer waits for the user. The end of the generation stops
                    // the fetch and this wait, so a slow user cannot delay the rebalance.
                    deliver: fn(array $records) => $buffer->push(new Delivery($this, $records)),
                    failed: $this->end(...),
                );
            }

            // The heartbeat runs for the whole generation. The wait throws a fatal error
            // of the heartbeat or of the fetch.
            $this->ended->await();
        } finally {
            $this->isLive = false;

            // The heartbeat and the fetch stop also when close() has cancelled the caller.
            shield(function () use ($heartbeat) {
                stopDaemon($heartbeat);
                $this->consumer->stop();
            });
        }
    }

    /**
     * Ends the generation: with null when a rebalance is due, with the error that cannot be fixed otherwise.
     * Only the first call counts.
     */
    private function end(?\Throwable $error = null): void
    {
        if ($this->ended->isDone) {
            return;
        }

        // The batches of this generation in the buffer are dropped from now on.
        $this->isLive = false;

        if ($error === null) {
            $this->ended->complete(null);
        } else {
            $this->ended->fail($error);
        }
    }

    /**
     * Throws only {@see Cancelled}: its end goes to {@see $ended}.
     */
    private function heartbeat(): void
    {
        try {
            while (true) {
                delay($this->group->heartbeatInterval);

                $response = $this->coordinator->request(
                    new Generated\HeartbeatRequest(
                        groupId: $this->group->groupId,
                        generationId: $this->membership->generationId,
                        memberId: $this->membership->memberId,
                        groupInstanceId: $this->group->groupInstanceId,
                    ),
                );

                $errors = Errors::for($response);

                if ($errors->empty()) {
                    continue;
                }

                // The coordinator wants us to rejoin: a normal, expected outcome.
                if ($errors->has(ErrorCode::RebalanceInProgress, ErrorCode::IllegalGeneration, ErrorCode::UnknownMemberID)) {
                    // @infection-ignore-all
                    $this->logger->info('rebalance signalled by heartbeat', [
                        'error' => (string) $errors,
                        'generationId' => $this->membership->generationId,
                    ]);

                    $this->end();

                    return;
                }

                throw new Exception\ProtocolError($errors);
            }
        } catch (Cancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $e) {
            $this->end($e);
        }
    }
}
