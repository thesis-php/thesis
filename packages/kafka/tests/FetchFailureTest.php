<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Kafka\Compressor\Codec;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Exception\UnsupportedCodec;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

#[Retry(maxAttempts: 5, markFlaky: true)]
final readonly class FetchFailureTest
{
    #[Test]
    public function directConsumerThrowsUnknownCodec(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = self::compressedTopic($kafka);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                decompressors: new Compressor\Registry(),
                autoOffsetReset: AutoOffsetReset::Earliest,
            ));

            self::assertUnknownCodec($consumer);
        });
    }

    #[Test]
    public function groupConsumerThrowsUnknownCodecAndLeaves(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = self::compressedTopic($kafka);
            $groupId = $kafka->groupId();

            $consumer = $kafka->groupConsumer($topic, groupId: $groupId, decompressors: new Compressor\Registry());

            self::assertUnknownCodec($consumer);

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
    public function subscriptionAwaitThrowsUnknownCodec(): void
    {
        Kafka::connect()->timeout(sec(20))->test(static function (Kafka $kafka): void {
            $topic = self::compressedTopic($kafka);

            $subscription = $kafka->subscribe(
                $topic,
                static fn() => Assert::fail('The handler must not get records.'),
                new Consumer\Config(
                    decompressors: new Compressor\Registry(),
                    autoOffsetReset: AutoOffsetReset::Earliest,
                ),
            );

            $failure = thrown($subscription->await(...));

            Assert::instanceOf($failure, UnsupportedCodec::class);
            Assert::same($failure->codec, Codec::Gzip);
        });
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
     * A failure of a daemon of the consumer would fail the group of the run, and with it the test.
     */
    private static function assertUnknownCodec(Consumer $consumer): void
    {
        $failure = thrown(static fn() => timeout(sec(10), static function () use ($consumer): void {
            foreach ($consumer->consume() as $_) {
                Assert::fail('The consumer must not read records.');
            }
        }));

        Assert::instanceOf($failure, UnsupportedCodec::class);
        Assert::same($failure->codec, Codec::Gzip);
    }
}
