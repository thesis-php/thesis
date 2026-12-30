<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Expect;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Consumer\ConsumeMode;
use Thesis\Kafka\Exception\ConsumerBusy;
use Thesis\Kafka\Exception\ConsumerClosed;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Exception\UnsupportedCodec;
use Thesis\Kafka\Testing\Kafka;
use Time\Duration;
use function Thesis\Async\all;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;

#[Retry(maxAttempts: 5, markFlaky: true)]
final readonly class ConsumerLifecycleTest
{
    #[Test]
    public function directDroppedIterableFreesConsumer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 1);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest));
            $consumer->consume();

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);
        });
    }

    #[Test]
    public function groupDroppedIterableFreesConsumer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 1);

            $consumer = $kafka->groupConsumer($topic);
            $consumer->consume();

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);
        });
    }

    #[Test]
    public function groupConcurrentConsumeThrowsConsumerBusy(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $consumer = $kafka->groupConsumer($kafka->topic());

            Expect
                ::exception(ConsumerBusy::class)
                ->withMessage('consume() is already running on this consumer; only one consume() loop may be active at a time.')
            ;

            // The iterable of the first call is the result of its task, so it holds the consumer.
            all([
                static fn() => $consumer->consume(),
                static fn() => $consumer->consume(),
            ]);
        });
    }

    #[Test]
    public function directCancellationKeepsBufferedBatches(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 10);

            self::assertCancellationKeepsBatches(
                $kafka,
                $tasks,
                $kafka->directConsumer($topic, new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest)),
            );
        });
    }

    #[Test]
    public function groupCancellationKeepsBufferedBatches(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 10);

            self::assertCancellationKeepsBatches($kafka, $tasks, $kafka->groupConsumer($topic));
        });
    }

    #[Test]
    public function directYieldsNoBatchAfterClose(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 10);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest));

            $seen = timeout(sec(10), static function () use ($consumer): array {
                $seen = [];

                foreach ($consumer->consume() as $batch) {
                    $seen[] = self::values($batch);
                    $consumer->close();
                }

                return $seen;
            });

            Assert::same($seen, [['p0-0']]);
        });
    }

    #[Test]
    public function directPollReturnsBuffer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 10);

            self::assertPollReturnsBuffer(
                $kafka,
                $kafka->directConsumer($topic, new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest)),
            );
        });
    }

    #[Test]
    public function groupPollReturnsBuffer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 10);

            self::assertPollReturnsBuffer($kafka, $kafka->groupConsumer($topic));
        });
    }

    #[Test]
    public function directPollWithNothingIsEmpty(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $consumer = $kafka->directConsumer($kafka->topic(), new Consumer\Config(
                pollTimeout: ms(500),
                autoOffsetReset: AutoOffsetReset::Earliest,
            ));

            // The poll timeout of the config limits the wait.
            [$batches, $elapsed] = self::measure(static fn() => iterator_to_array(
                $consumer->consume(ConsumeMode::Poll),
                preserve_keys: false,
            ));

            Assert::same($batches, []);
            Assert::true($elapsed >= 0.4, \sprintf('Poll ended after %.2f s.', $elapsed));
        });
    }

    #[Test]
    public function groupPollWithNothingIsEmpty(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $consumer = $kafka->groupConsumer($kafka->topic());

            // The poll timeout of the config (1 s) limits the wait.
            [$batches, $elapsed] = self::measure(static fn() => iterator_to_array(
                $consumer->consume(ConsumeMode::Poll),
                preserve_keys: false,
            ));

            Assert::same($batches, []);
            Assert::true($elapsed >= 0.4, \sprintf('Poll ended after %.2f s.', $elapsed));
        });
    }

    #[Test]
    public function directUsesPrefetchBufferSize(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 20);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                pollTimeout: sec(10),
                autoOffsetReset: AutoOffsetReset::Earliest,
                prefetchBufferSize: 1,
            ));

            $first = iterator_to_array($consumer->consume(ConsumeMode::Poll), preserve_keys: false);

            // Gives the fetch time to fill the buffer again.
            delay(ms(500));

            $second = iterator_to_array($consumer->consume(ConsumeMode::Poll), preserve_keys: false);

            // The buffer holds one batch. The fetch waits with one more batch.
            Assert::count($second, 2);

            $values = array_merge(...array_map(self::values(...), [...$first, ...$second]));
            Assert::same($values, array_map(static fn(int $i) => "p0-{$i}", range(0, \count($values) - 1)));
        });
    }

    #[Test]
    public function directFatalErrorClosesConsumer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $consumer = $kafka->directConsumer(self::compressedTopic($kafka), new Consumer\Config(
                decompressors: new Compressor\Registry(),
                autoOffsetReset: AutoOffsetReset::Earliest,
            ));

            self::assertFatalErrorCloses($consumer);
        });
    }

    #[Test]
    public function groupFatalErrorClosesConsumer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $consumer = $kafka->groupConsumer(self::compressedTopic($kafka), decompressors: new Compressor\Registry());

            self::assertFatalErrorCloses($consumer);
        });
    }

    #[Test]
    public function groupFatalErrorReleasesConsumer(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = self::compressedTopic($kafka);
            $groupId = $kafka->groupId();

            $consumer = $kafka->groupConsumer(
                $topic,
                groupId: $groupId,
                autocommit: true,
                autocommitInterval: ms(200),
                decompressors: new Compressor\Registry(),
            );

            // The fatal error of this scenario ends every task of the consumer.
            $left = $kafka->tasksLeftAfter(static function () use ($consumer): void {
                Assert::instanceOf(self::consumeFailure($consumer), UnsupportedCodec::class);
            });

            Assert::same($left, []);

            // The session timeout is 6 s. A member that is gone sooner has left the group.
            $kafka
                ->poll(static fn() => $kafka->groupMembers($groupId))
                ->expecting('a group without members')
                ->within(sec(3))
                ->describedBy(static fn(array $members) => implode(', ', $members))
                ->until(static fn(array $members) => $members === [])
            ;
        });
    }

    #[Test]
    public function groupCommitAfterCloseThrowsConsumerClosed(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 1);

            $groupId = $kafka->groupId();
            $consumer = $kafka->groupConsumer($topic, $groupId);
            $records = $kafka->consume($consumer, count: 1);

            $consumer->close();

            self::assertCommitsThrowConsumerClosed($consumer, $records);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);
        });
    }

    #[Test]
    public function groupCommitAfterFatalErrorThrowsConsumerClosed(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = self::compressedTopic($kafka);
            $records = $kafka->consume($kafka->groupConsumer($topic), count: 1);

            $groupId = $kafka->groupId();
            $consumer = $kafka->groupConsumer($topic, $groupId, decompressors: new Compressor\Registry());

            // The fatal error of this scenario.
            Assert::instanceOf(self::consumeFailure($consumer), UnsupportedCodec::class);

            self::assertCommitsThrowConsumerClosed($consumer, $records);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);
        });
    }

    #[Test]
    public function groupTimeLimitThrowsRequestTimedOut(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(30))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 1);

            [$proxy, $consumer] = $kafka->proxiedGroupConsumer(
                $topic,
                requestTimeout: sec(1),
                heartbeatInterval: ms(300),
            );

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            $proxy->silence();

            $failure = self::consumeFailure($consumer, sec(20));

            Assert::instanceOf($failure, RequestTimedOut::class);
            Assert::instanceOf($failure->getPrevious(), TimedOut::class);
            Assert::same(self::closedError($consumer), ConsumerClosed::class);
        });
    }

    #[Test]
    public function closeBeforeConsumeClosesConsumer(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            // A client cannot start on a broken peer. So the client starts behind a proxy, and then every
            // connection to the broker fails. The consumers must not connect.
            [$proxy, $client] = $kafka->proxiedClient();
            $proxy->disconnect();
            $accepted = $proxy->accepted;

            $direct = $kafka->directConsumer(
                'any-topic',
                new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
                $client,
            );
            $group = $kafka->groupConsumer('any-topic', client: $client);

            $direct->close();
            $group->close();

            Assert::same(self::closedError($direct), ConsumerClosed::class);
            Assert::same(self::closedError($group), ConsumerClosed::class);
            Assert::same($proxy->accepted, $accepted);
        });
    }

    #[Test]
    public function directFailedSetupRunsAgain(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 1);

            [$proxy, $consumer] = $kafka->proxiedConsumer(
                $topic,
                new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
                requestTimeout: sec(1),
            );

            $proxy->disconnect();

            // The failure of the setup, not the time limit.
            $failure = self::consumeFailure($consumer, mode: ConsumeMode::Poll);

            Assert::instanceOf($failure, Exception::class);
            Assert::true(!$failure instanceof ConsumerClosed, 'The consumer must not be closed.');

            $proxy->reconnect();

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);
        });
    }

    #[Test]
    public function directCloseDuringSetupWins(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();

            [$proxy, $consumer] = $kafka->proxiedConsumer(
                $topic,
                new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
                requestTimeout: sec(10),
            );

            $proxy->silence();

            $read = $tasks->task(static fn() => timeout(sec(20), static fn() => iterator_to_array(
                $consumer->consume(ConsumeMode::Poll),
                preserve_keys: false,
            )));

            // Gives the setup time to send its first request.
            delay(ms(500));

            $consumer->close();

            Assert::same(timeout(sec(5), $read->await(...)), []);
            Assert::same(self::closedError($consumer), ConsumerClosed::class);
        });
    }

    #[Test]
    public function subscriptionClosedFromHandler(): void
    {
        Kafka::connect()->timeout(sec(15))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, count: 5);

            /** @var list<list<?string>> */
            $seen = [];
            $closed = false;
            /** @var ?ConsumerSubscription */
            $subscription = null;

            $subscription = $kafka->subscribe(
                $topic,
                static function (array $records) use (&$subscription, &$seen, &$closed): void {
                    $seen[] = self::values($records);

                    \assert($subscription instanceof ConsumerSubscription);
                    $subscription->close();
                    $closed = true;
                },
                new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
            );

            $subscription->await();

            Assert::true($closed, 'close() from the handler must return.');
            Assert::same($seen, [['p0-0']]);
        });
    }

    #[Test]
    public function subscriptionRunsWithoutHandle(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();

            /** @var list<?string> */
            $seen = [];

            $kafka->client->consume(
                $topic,
                static function (array $records, ConsumerSession $session) use (&$seen): void {
                    $seen = [...$seen, ...self::values($records)];
                    $session->close();
                },
                new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
            );

            // The handle of the subscription is gone already. The record comes later.
            delay(ms(500));
            self::produceBatches($kafka->producer(), $topic, count: 1);

            $values = $kafka
                ->poll(static function () use (&$seen): array {
                    /** @var list<?string> $seen */
                    return $seen;
                })
                ->expecting('the record in the handler')
                ->until(static fn(array $values) => $values !== [])
            ;

            Assert::same($values, ['p0-0']);
        });
    }

    private static function assertCancellationKeepsBatches(Kafka $kafka, Group $tasks, Consumer $consumer): void
    {
        Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

        // Gives the fetch time to fill the buffer. So batches are ready when the cancellation fires.
        delay(ms(500));

        /** @var ?Task<void> */
        $reader = null;
        $seen = [];

        // The reader cancels its own task in the body. The cancellation ends the iteration before the next batch.
        $reader = $tasks->task(static function () use ($consumer, &$reader, &$seen): void {
            foreach ($consumer->consume(ConsumeMode::Stream) as $batch) {
                $seen[] = self::values($batch);
                $reader?->cancel();
            }
        });

        Assert::instanceOf(thrown($reader->await(...)), TaskCancelled::class);
        Assert::same($seen, [['p0-1']]);

        $rest = self::values($kafka->consume($consumer, count: 8));
        Assert::same($rest, array_map(static fn(int $i) => "p0-{$i}", range(2, 9)));
    }

    private static function assertPollReturnsBuffer(Kafka $kafka, Consumer $consumer): void
    {
        Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

        // Gives the fetch time to fill the buffer.
        delay(ms(500));

        [$batches, $elapsed] = self::measure(static fn() => iterator_to_array(
            $consumer->consume(ConsumeMode::Poll),
            preserve_keys: false,
        ));

        Assert::true(\count($batches) > 1, \sprintf('Poll gave %d batches.', \count($batches)));
        Assert::true($elapsed < 2.0, \sprintf('Poll took %.2f s.', $elapsed));

        $values = array_merge(...array_map(self::values(...), $batches));
        Assert::same($values, array_map(static fn(int $i) => "p0-{$i}", range(1, \count($values))));
    }

    private static function assertFatalErrorCloses(Consumer $consumer): void
    {
        Assert::instanceOf(self::consumeFailure($consumer), UnsupportedCodec::class);
        Assert::same(self::closedError($consumer), ConsumerClosed::class);

        $consumer->close();
    }

    /**
     * @param list<Consumer\Record> $records
     */
    private static function assertCommitsThrowConsumerClosed(Consumer $consumer, array $records): void
    {
        \assert($records !== []);

        $errors = [];

        foreach ([static fn() => $consumer->commitRecords($records), $consumer->commitUncommitted(...)] as $commit) {
            try {
                $commit();
                $errors[] = null;
            } catch (\Throwable $exception) {
                $errors[] = $exception::class;
            }
        }

        Assert::same($errors, [ConsumerClosed::class, ConsumerClosed::class]);
    }

    /**
     * Returns the class of the exception of the next consume(), null when it ends without one.
     * The poll timeout of the config limits the wait.
     *
     * @return ?class-string<\Throwable>
     */
    private static function closedError(Consumer $consumer): ?string
    {
        try {
            foreach ($consumer->consume(ConsumeMode::Poll) as $_) {
                Assert::fail('A closed consumer must not read records.');
            }
        } catch (\Throwable $exception) {
            return $exception::class;
        }

        return null;
    }

    /**
     * Reads from a consumer that must fail before it gives a record, and returns the failure.
     * The time limit ends the read with {@see TimedOut}.
     */
    private static function consumeFailure(
        Consumer $consumer,
        ?Duration $limit = null,
        ConsumeMode $mode = ConsumeMode::Stream,
    ): \Throwable {
        return thrown(static fn() => timeout($limit ?? sec(10), static function () use ($consumer, $mode): void {
            foreach ($consumer->consume($mode) as $_) {
                Assert::fail('The consumer must not read records.');
            }
        }));
    }

    /**
     * @return non-empty-string a topic with one record compressed with gzip
     */
    private static function compressedTopic(Kafka $kafka): string
    {
        $topic = $kafka->topic();

        $kafka
            ->producer(new Producer\Config(compressor: new Compressor\Gzip()))
            ->produceSync(new Producer\Record(value: 'compressed', topic: $topic, partition: 0))
        ;

        return $topic;
    }

    /**
     * One produce call makes one record batch: p0-0, p0-1, ...
     *
     * @param non-empty-string $topic
     * @param positive-int $count
     */
    private static function produceBatches(Producer $producer, string $topic, int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $producer->produceSync(new Producer\Record(value: "p0-{$i}", topic: $topic, partition: 0));
        }
    }

    /**
     * @param list<Consumer\Record> $records
     * @return list<?string>
     */
    private static function values(array $records): array
    {
        return array_map(static fn(Consumer\Record $record) => $record->value, $records);
    }

    /**
     * @template T
     * @param \Closure(): T $step
     * @return array{T, float}
     */
    private static function measure(\Closure $step): array
    {
        $start = now();
        $result = $step();

        return [$result, toSecFloat(now()->sub($start))];
    }
}
