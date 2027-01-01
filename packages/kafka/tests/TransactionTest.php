<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Consumer\ConsumeMode;
use Thesis\Kafka\Consumer\IsolationLevel;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\Setup;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;

final readonly class TransactionTest
{
    #[Test]
    public function closeStopsSessionWaitingForInput(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $tasks): void {
            $config = new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted, group: $kafka->groupConfig()->group);
            $session = $kafka->client->createTransactSession($kafka->topic(), $kafka->groupId(), $config);
            $loop = $tasks->task(static fn() => $session->process(static fn() => Assert::fail('Unexpected batch.')));
            \Thesis\Async\checkpoint();
            Assert::false($loop->isDone);
            $session->close();
            $loop->await();
            Assert::true($loop->isDone);
        });
    }

    #[Test]
    public function transactionAndProducerRejectCopies(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId());
            $tx = $producer->beginTransaction();

            foreach ([$producer, $tx] as $handle) {
                Assert::instanceOf(thrown(static fn() => clone $handle), \BadMethodCallException::class);
                Assert::instanceOf(thrown(static fn() => serialize($handle)), \BadMethodCallException::class);
            }

            $tx->abort();
            $producer->close();
        });
    }

    #[Test]
    public function lostCommitReplyRetiresTheProducer(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            [$proxy, $client] = $kafka->proxiedClient();
            $producer = $client->createTransactionalProducer($kafka->groupId(), new Producer\Config($topic));
            $tx = $producer->beginTransaction();
            $tx->produceSync(new Record('committed'));
            $proxy->delayAnswers(ms(3000));
            $error = thrown(static fn() => timeout(ms(300), $tx->commit(...)));
            Assert::instanceOf($error, TimedOut::class);
            $failure = thrown($tx->abort(...));
            Assert::instanceOf($failure, Exception\FatalTransaction::class);
            Assert::same(thrown($producer->beginTransaction(...)), $failure);
            $producer->close();
            $reader = $kafka->directConsumer($topic, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            Assert::same(array_column($kafka->consume($reader, 1), 'value'), ['committed']);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function stopAbortsEvenWhenOnlyTheHandleIsKept(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $client = $kafka->createClient();
            $config = new Producer\Config($kafka->topic());
            $tx = $client->createTransactionalProducer($kafka->groupId(), $config)->beginTransaction();
            $tx->produceSync(new Record('pending'));
            $client->stop();
            Assert::instanceOf(thrown($tx->commit(...)), Exception\InvalidTransactionState::class);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function fencedSendFailsPermanently(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $id = $kafka->groupId();
            $config = new Producer\Config($kafka->topic(partitions: 2));
            $first = $kafka->client->createTransactionalProducer($id, $config);
            $tx = $first->beginTransaction();
            $tx->produceSync(new Record('old', partition: 0));
            $second = $kafka->client->createTransactionalProducer($id, $config);
            $second->transactional(static fn(Transaction $tx) => $tx->produce(new Record('new', partition: 1)));
            // A new partition forces registration. An already registered one can return InvalidTxnState on Kafka 3.9.
            $error = thrown(static fn() => $tx->produceSync(new Record('stale', partition: 1)));
            Assert::instanceOf($error, Exception\ProducerFenced::class);
            Assert::same(thrown($tx->abort(...)), $error);
            Assert::same(thrown($first->beginTransaction(...)), $error);
            $first->close();
            $second->close();
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function leavingAfterSendingOffsetsVetoesCommit(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $input = $kafka->topic();
            $kafka->producer(new Producer\Config($input))->produceSync(new Record('a'));
            $config = new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted, group: $kafka->groupConfig()->group);
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId());
            $consumer = $kafka->client->createConsumer($input, $config);
            $records = $kafka->consume($consumer, 1);
            \assert($records !== []);
            $tx = $producer->beginTransaction();
            $direct = $kafka->directConsumer($input);
            Assert::instanceOf(thrown(static fn() => $tx->sendOffsets($direct, $records)), Exception\InvalidConfiguration::class);
            $tx->sendOffsets($consumer, $records);
            Assert::instanceOf(thrown($consumer->commitUncommitted(...)), Exception\InvalidTransactionState::class);
            $consumer->close();
            Assert::instanceOf(thrown($tx->commit(...)), Exception\AbortableTransaction::class);
            $tx->abort();
            $next = $kafka->client->createConsumer($input, $config);
            Assert::same(array_column($kafka->consume($next, 1), 'value'), ['a']);
            $producer->close();
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function cancellationAbortsBeforeReturning(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId(), new Producer\Config($topic));
            $producer->transactional(static fn(Transaction $tx) => $tx->produceSync(new Record('before')));
            /** @var Deferred<null> */
            $ready = new Deferred();
            $task = $tasks->task(static fn() => $producer->transactional(static function (Transaction $tx) use ($ready): void {
                $tx->produceSync(new Record('cancelled'));
                $ready->complete(null);
                /** @var Deferred<null> */
                $wait = new Deferred();
                $wait->await();
            }));
            $ready->await();
            $task->cancel();
            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
            $producer->transactional(static fn(Transaction $tx) => $tx->produce(new Record('after')));
            $producer->close();
            $reader = $kafka->directConsumer($topic, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            Assert::same(array_column($kafka->consume($reader, 2), 'value'), ['before', 'after']);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function failedFirstSendCanBeAborted(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(configs: ['max.message.bytes' => '1024']);
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId(), new Producer\Config($topic));
            $tx = $producer->beginTransaction();
            $error = thrown(static fn() => $tx->produceSync(new Record(str_repeat('x', 2048))));
            Assert::instanceOf($error, Exception\AbortableTransaction::class);
            Assert::same(thrown(static fn() => $tx->produce(new Record('ignored'))), $error);
            $tx->abort();
            $producer->transactional(static fn(Transaction $tx) => $tx->produce(new Record('after')));
            $producer->close();
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function rebalanceAbortsAndReplays(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka, Group $tasks): void {
            $input = $kafka->topic(partitions: 2);
            $output = $kafka->topic();
            $source = $kafka->producer(new Producer\Config($input));
            $source->produceSync([new Record('a', partition: 0), new Record('b', partition: 1)]);
            $config = new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted, group: $kafka->groupConfig(heartbeatInterval: ms(200))->group);
            $producer = new Producer\Config($output);
            $firstSession = $kafka->client->createTransactSession($input, $kafka->groupId(), $config, $producer);
            $secondSession = $kafka->client->createTransactSession($input, $kafka->groupId(), $config, $producer);
            $copy = static function (array $batch, Transaction $tx): void {
                foreach ($batch as $record) {
                    \assert($record instanceof Consumer\Record);
                    $tx->produce(new Record($record->value));
                }
            };
            $attempts = 0;
            /** @var Deferred<null> */
            $joined = new Deferred();
            $firstSession->process(static function (array $batch, Transaction $tx) use (
                $firstSession,
                $secondSession,
                $copy,
                $tasks,
                $joined,
                &$attempts,
            ): void {
                if (++$attempts === 1) {
                    $tx->produceSync(new Record('stale'));
                    $handle = static function (array $batch, Transaction $tx) use ($copy, $joined): void {
                        $copy($batch, $tx);
                        $joined->complete(null);
                    };
                    $tasks->task(static fn() => $secondSession->process($handle));
                    $joined->await();

                    return;
                }

                $copy($batch, $tx);
                $firstSession->close();
            });
            Assert::same($attempts, 2);
            $secondSession->close();
            $kafka->producer($producer)->produceSync(new Record('end'));
            $reader = $kafka->directConsumer($output, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            $values = array_column($kafka->consume($reader, 3), 'value');
            sort($values);
            Assert::same($values, ['a', 'b', 'end']);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function closeAbortsAndConfigurationIsChecked(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $id = $kafka->groupId();

            foreach ([new Producer\Config(acks: Producer\Acks::Leader), new Producer\Config(maxInflightProduceRequest: 2)] as $invalid) {
                Assert::instanceOf(thrown(static fn() => $kafka->client->createTransactionalProducer($id, $invalid)), Exception\InvalidConfiguration::class);
            }

            foreach ([
                new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted),
                $kafka->groupConfig(),
                new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted, group: $kafka->groupConfig(autocommit: true)->group),
            ] as $invalid) {
                Assert::instanceOf(thrown(static fn() => $kafka->client->createTransactSession($topic, $id, $invalid)), Exception\InvalidConfiguration::class);
            }

            $config = new Producer\Config($topic, flushManually: true);
            $producer = $kafka->client->createTransactionalProducer($id, $config);
            $tx = $producer->beginTransaction();
            $tx->produceSync(new Record('hidden'));
            $producer->close();
            Assert::instanceOf(thrown($tx->commit(...)), Exception\InvalidTransactionState::class);
            $next = $kafka->client->createTransactionalProducer($id, $config);
            $next->transactional(static function (Transaction $tx): void {
                Assert::instanceOf(thrown($tx->commit(...)), Exception\InvalidTransactionState::class);
                $tx->produce(new Record('visible'));
            });
            $next->close();
            $reader = $kafka->directConsumer($topic, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            Assert::same(array_column($kafka->consume($reader, 1), 'value'), ['visible']);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function offsetsFollowTheTransaction(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $input = $kafka->topic();
            $output = $kafka->topic();
            $kafka->producer(new Producer\Config($input))->produceSync([new Record('a'), new Record('b'), new Record('c')]);
            $config = new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted, group: $kafka->groupConfig()->group);
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId(), new Producer\Config($output));
            $consumer = $kafka->client->createConsumer($input, $config);
            $records = $kafka->consume($consumer, 3);
            \assert($records !== []);
            $tx = $producer->beginTransaction();
            $tx->produce(new Record('hidden'));
            $tx->sendOffsets($consumer, $records);
            $tx->abort();
            $consumer->close();

            $consumer = $kafka->client->createConsumer($input, $config);
            $again = $kafka->consume($consumer, 3);
            \assert(isset($again[0], $again[1]));
            Assert::same(array_column($again, 'value'), ['a', 'b', 'c']);
            $tx = $producer->beginTransaction();
            $tx->produce(new Record('result'));
            $tx->sendOffsets($consumer, $again[1]);
            $tx->sendOffsets($consumer, $again[0]);
            $tx->commit();
            $consumer->close();
            $producer->close();

            $next = $kafka->client->createConsumer($input, $config);
            Assert::same(array_column($kafka->consume($next, 1), 'value'), ['c']);
            $reader = $kafka->directConsumer($output, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            Assert::same(array_column($kafka->consume($reader, 1), 'value'), ['result']);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function sessionReplaysAfterFailure(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $input = $kafka->topic();
            $output = $kafka->topic();
            $source = $kafka->producer(new Producer\Config($input));
            $source->produceSync(new Record('first'));
            $config = new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted, group: $kafka->groupConfig()->group);
            $session = $kafka->client->createTransactSession($input, $kafka->groupId(), $config, new Producer\Config($output));
            // A rebalance error from another transaction belongs to the handler.
            $failure = new Exception\AbortableTransaction('other', Protocol\ErrorCode::RebalanceInProgress, new \RuntimeException());
            $error = thrown(static fn() => $session->process(static function (array $batch, Transaction $tx) use ($failure): never {
                $tx->produceSync(new Record('hidden'));

                throw $failure;
            }));
            Assert::same($error, $failure);
            $seen = [];
            $session->process(static function (array $batch, Transaction $tx) use ($session, $source, &$seen): void {
                foreach ($batch as $record) {
                    $seen[] = $record->value;
                    $tx->produce(new Record($record->value));
                }

                if (\count($seen) === 1) {
                    $source->produceSync(new Record('second'));
                } else {
                    $session->close();
                }
            });
            Assert::same($seen, ['first', 'second']);
            $session->close();
            $source->produceSync(new Record('next'));
            $next = $kafka->client->createConsumer($input, $config);
            Assert::same(array_column($kafka->consume($next, 1), 'value'), ['next']);
            $reader = $kafka->directConsumer($output, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            Assert::same(array_column($kafka->consume($reader, 2), 'value'), ['first', 'second']);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function commitsAcrossPartitionsAndExpiresTheHandle(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId(), new Producer\Config($topic));
            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                maxWait: ms(100),
                pollTimeout: ms(300),
                isolationLevel: IsolationLevel::ReadCommitted,
            ));
            $tx = $producer->beginTransaction();
            Assert::instanceOf(thrown($producer->beginTransaction(...)), Exception\InvalidTransactionState::class);
            $first = $tx->produce(new Record('first', partition: 0));
            $tx->produce(new Record('second', partition: 1));
            $tx->flush();
            Assert::same($first->await()->offset, 0);
            Assert::same(iterator_to_array($consumer->consume(ConsumeMode::Poll)), []);
            $tx->commit();

            $values = array_column($kafka->consume($consumer, 2), 'value');
            sort($values);
            Assert::same($values, ['first', 'second']);
            $next = $producer->beginTransaction();
            Assert::instanceOf(thrown(static fn() => $tx->produce(new Record('old'))), Exception\InvalidTransactionState::class);
            $next->abort();
            $producer->close();
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function abortAndCommitWithInterleavedProducers(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $config = new Producer\Config($topic);
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId(), $config);
            $other = $kafka->client->createTransactionalProducer($kafka->groupId(), $config);
            $plain = $kafka->producer($config);
            $tx = $producer->beginTransaction();
            $tx->produceSync(new Record('hidden'));
            $plain->produceSync(new Record('plain'));
            $value = $other->transactional(static function (Transaction $tx) {
                $tx->produce(new Record('other'));

                return 42;
            });
            Assert::same($value, 42);
            $tx->produce(new Record('hidden too'));
            $tx->abort();
            $producer->transactional(static fn(Transaction $tx) => $tx->produce(new Record('visible')));
            $producer->close();
            $other->close();

            foreach ([null, new Consumer\GroupConfig($kafka->groupId())] as $group) {
                $reader = $kafka->client->createConsumer($topic, new Consumer\Config(
                    isolationLevel: IsolationLevel::ReadCommitted,
                    group: $group,
                ));
                Assert::same(array_column($kafka->consume($reader, 3), 'value'), ['plain', 'other', 'visible']);
                $reader->close();
            }

            Assert::same(
                array_column($kafka->consume($kafka->directConsumer($topic), 5), 'value'),
                ['hidden', 'plain', 'other', 'hidden too', 'visible'],
            );
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function fencingIsPermanent(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $id = $kafka->groupId();
            $config = new Producer\Config($kafka->topic());
            $first = $kafka->client->createTransactionalProducer($id, $config);
            $tx = $first->beginTransaction();
            $tx->produceSync(new Record('old'));
            $second = $kafka->client->createTransactionalProducer($id, $config);
            $replacement = $second->beginTransaction();
            $error = thrown($tx->commit(...));
            Assert::instanceOf($error, Exception\ProducerFenced::class);
            Assert::same(thrown($first->beginTransaction(...)), $error);
            $first->close();
            $replacement->produce(new Record('new'));
            $replacement->commit();
            $second->close();
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function failedBatchVetoesCommitAndAbortRecovers(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(configs: ['max.message.bytes' => '1024']);
            $producer = $kafka->client->createTransactionalProducer($kafka->groupId(), new Producer\Config($topic));
            $tx = $producer->beginTransaction();
            $tx->produceSync(new Record('before'));
            $failed = $tx->produce(new Record(str_repeat('x', 2048)));
            $error = thrown($tx->commit(...));
            Assert::instanceOf($error, Exception\AbortableTransaction::class);
            Assert::same($kafka->errorOf($failed), $error);
            $tx->abort();
            $producer->transactional(static fn(Transaction $tx) => $tx->produce(new Record('after')));
            $producer->close();
            $reader = $kafka->directConsumer($topic, new Consumer\Config(isolationLevel: IsolationLevel::ReadCommitted));
            Assert::same(array_column($kafka->consume($reader, 1), 'value'), ['after']);
        });
    }
}
