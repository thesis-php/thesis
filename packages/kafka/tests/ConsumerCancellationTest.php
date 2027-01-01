<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Consumer\ConsumeMode;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\MemoryLog;
use Thesis\Kafka\Testing\Proxy;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class ConsumerCancellationTest
{
    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function cancelledCoordinatorRequestKeepsCoordinator(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->timeout(sec(15))->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic();
            $groupId = $kafka->groupId();
            // The coordinator holds a JoinGroup at most this long.
            $rebalanceTimeout = ms(1500);

            // The first member hears of a rebalance soon.
            $first = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                heartbeatInterval: ms(300),
            );
            $first->consume();
            self::waitFor($kafka, $log, 'joined group', 1);

            // The second member does not heartbeat for 5 s. So it does not rejoin
            // at the next rebalance, and the coordinator holds the JoinGroup of the
            // first member until the rebalance timeout.
            $second = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                heartbeatInterval: sec(5),
            );
            $second->consume();
            self::waitFor($kafka, $log, 'joined group', 3);

            $signals = \count($log->records('rebalance signalled by heartbeat'));

            $third = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                heartbeatInterval: sec(5),
            );
            $third->consume();
            self::waitFor($kafka, $log, 'rebalance signalled by heartbeat', $signals + 1);

            // Gives the first member time to send its JoinGroup.
            delay(ms(200));

            $discovered = \count($log->records('group coordinator discovered'));
            Assert::same($discovered, 3);

            // close() cancels the held JoinGroup. Then it sends LeaveGroup to the same coordinator.
            $first->close();

            Assert::count($log->records('group coordinator invalidated'), 0);
            Assert::count($log->records('group coordinator discovered'), $discovered);
            Assert::count($log->records('leave group failed'), 0);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function cancelledCallerDoesNotFailSetupOfOtherCaller(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();

            $kafka->producer()->produceSync([
                new Producer\Record(value: 'v-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'v-1', topic: $topic, partition: 0),
            ]);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                pollTimeout: sec(10),
                autoOffsetReset: AutoOffsetReset::Earliest,
            ));

            // Both calls wait for the same setup of the consumer.
            $cancelled = $tasks->task(static fn() => $consumer->consume(ConsumeMode::Poll));
            $other = $tasks->task(static function () use ($consumer): array {
                $values = [];

                foreach ($consumer->consume(ConsumeMode::Poll) as $batch) {
                    foreach ($batch as $record) {
                        $values[] = $record->value;
                    }
                }

                return $values;
            });

            checkpoint();
            $cancelled->cancel();

            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);
            Assert::same($other->await(), ['v-0', 'v-1']);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function setupEndsWhenBrokerDoesNotAnswer(): void
    {
        /** @var ?Proxy */
        $stalling = null;

        // Each retry of the metadata request makes the open connections silent.
        // So the next attempt of the setup waits for an answer that never comes.
        $log = new MemoryLog(static function (LogRecord $record) use (&$stalling): void {
            if ($record->message === 'operation failed, retrying'
                && ($record->context['operation'] ?? null) === 'metadata') {
                $stalling?->stall();
            }
        });

        Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->timeout(sec(15))->test(static function (
            Kafka $kafka,
            Group $tasks,
        ) use (&$stalling): void {
            [$proxy, $client] = $kafka->proxiedClient(requestTimeout: sec(1));

            // The topic does not exist yet, so the setup retries the metadata request.
            $topic = $kafka->topicName();
            $consumer = $kafka->directConsumer(
                $topic,
                new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
                $client,
            );

            $stalling = $proxy;
            $cancelled = $tasks->task(static fn() => $consumer->consume(ConsumeMode::Poll));

            checkpoint();
            $cancelled->cancel();

            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

            // Nobody waits for the setup now. It must end by itself.
            // A new caller waits for the same setup and gets its error.
            $kafka
                ->poll(static function () use ($consumer): ?string {
                    // The cancellation of the wait by its time limit is not an Exception, it goes through.
                    try {
                        $consumer->consume(ConsumeMode::Poll);
                    } catch (Exception $exception) {
                        return $exception::class;
                    }

                    return null;
                })
                ->expecting('the end of the setup')
                ->until(static fn(?string $error) => $error === RequestTimedOut::class)
            ;
            $stalling = null;

            $kafka->topic(name: $topic);
            $kafka->producer()->produceSync([
                new Producer\Record(value: 'v-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'v-1', topic: $topic, partition: 0),
            ]);

            $values = $kafka
                ->poll(static function () use ($consumer): array {
                    $values = [];

                    try {
                        foreach ($consumer->consume(ConsumeMode::Poll) as $batch) {
                            foreach ($batch as $record) {
                                $values[] = $record->value;
                            }
                        }
                    } catch (RequestTimedOut) {
                        // The first setup leaves a silent connection open. The next setup
                        // waits for its request timeout, closes the connection and fails.
                    }

                    return $values;
                })
                ->expecting('records of the topic')
                ->until(static fn(array $values) => $values !== [])
            ;

            Assert::same($values, ['v-0', 'v-1']);
        });
    }

    /**
     * @param non-empty-string $message
     */
    private static function waitFor(Kafka $kafka, MemoryLog $log, string $message, int $count): void
    {
        $kafka
            ->poll(static fn() => \count($log->records($message)))
            ->expecting(\sprintf('%d log records "%s"', $count, $message))
            ->until(static fn(int $seen) => $seen >= $count)
        ;
    }
}
