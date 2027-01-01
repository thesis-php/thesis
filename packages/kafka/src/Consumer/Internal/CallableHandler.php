<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\FiberLocal;
use Thesis\Async\Group;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\ConsumerSession;
use Thesis\Kafka\ConsumerSubscription;
use Thesis\Kafka\Exception;

/**
 * The loop runs as a daemon of the client's group until {@see close()} or an error,
 * also when nobody keeps this handle.
 *
 * @internal
 */
final class CallableHandler implements ConsumerSubscription
{
    /**
     * The end of the loop: completes when it ends, fails with the error of the handler or of the consumer.
     * The error stays here and does not escape the daemon, which would cancel the client's group.
     *
     * @var ?Deferred<null>
     */
    private ?Deferred $outcome = null;

    /**
     * True only in the fiber of the loop, while it runs the handler.
     *
     * @var FiberLocal<bool>
     */
    private readonly FiberLocal $insideLoop;

    private bool $isClosed = false;

    /**
     * @param Group $group the group of the client: it runs the loop
     */
    public function __construct(
        private readonly Group $group,
        private readonly Consumer $consumer,
    ) {
        $this->insideLoop = new FiberLocal(false);
    }

    /**
     * @param callable(non-empty-list<Consumer\Record>, ConsumerSession): void $handler
     * @throws Exception\ConsumerBusy
     */
    public function handle(callable $handler): void
    {
        if ($this->outcome !== null) {
            throw new Exception\ConsumerBusy();
        }

        /** @var Deferred<null> */
        $outcome = new Deferred();

        $this->group->daemon(function () use ($handler, $outcome) {
            try {
                $this->insideLoop->with(true, function () use ($handler) {
                    // A consumer that is closed before the loop starts would throw ConsumerClosed.
                    if ($this->isClosed) {
                        return;
                    }

                    foreach ($this->consumer->consume() as $records) {
                        $handler($records, $this->consumer);
                    }
                });

                $this->consumer->close();
                $outcome->complete(null);
            } catch (Cancelled $cancelled) {
                // The client's group was cancelled. Report a library error to the waiting task.
                $outcome->fail(new Exception\ConsumerClosed(previous: $cancelled));
                $this->closeAfterError();

                throw $cancelled;
            } catch (\Throwable $exception) {
                $outcome->fail($exception);
                $this->closeAfterError();
            }
        }, label: 'kafka consumer subscription');

        $this->outcome = $outcome;
    }

    #[\Override]
    public function close(): void
    {
        $this->isClosed = true;

        // A closed consumer gives no other batch, so the loop ends after the current batch.
        $this->consumer->close();

        // The handler waits for this call, so the loop cannot end before it returns.
        if (!$this->insideLoop->get()) {
            $this->await();
        }
    }

    #[\Override]
    public function await(): null
    {
        return $this->outcome?->await();
    }

    /**
     * The loop has failed or was cancelled: its end is in {@see $outcome}, an error of the close would hide it.
     */
    private function closeAfterError(): void
    {
        try {
            $this->consumer->close();
        } catch (Exception) {
        }
    }
}
