<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Thesis\Kafka\Exception\ConsumerClosed;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use Thesis\Kafka\Testing\Kafka;

final readonly class CompressionTest
{
    /**
     * @return array<string, array{Compressor}>
     */
    public static function codecs(): array
    {
        return [
            'snappy' => [new Compressor\Snappy()],
            'lz4' => [new Compressor\Lz4()],
            'zstd' => [new Compressor\Zstd()],
            'gzip' => [new Compressor\Gzip()],
        ];
    }

    #[Test]
    #[DataProvider([self::class, 'codecs'])]
    public function readsLargeBatchCompressedByBroker(Compressor $codec): void
    {
        Kafka::test(static function (Kafka $kafka) use ($codec) {
            $topic = $kafka->topic(configs: [
                'compression.type' => strtolower($codec->codec()->name),
                'max.message.bytes' => (string) (4 << 20),
            ]);
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic, batchSize: 4 << 20));
            $values = array_map(static fn(int $i) => str_repeat((string) $i, 512 << 10), range(1, 5));
            $producer->produceSync(array_map(static fn(string $value) => new Producer\Record($value), $values));

            $records = $kafka->consume($kafka->directConsumer($topic), count: 5);
            Assert::same(array_column($records, 'value'), $values);

            $limited = $kafka->directConsumer($topic, new Consumer\Config(maxDecompressedBytes: 2 << 20));
            $error = thrown(static fn() => iterator_to_array($limited->consume()));
            Assert::instanceOf($error, DecompressedSizeExceeded::class);
            Assert::same($error->codec, $codec->codec());
        });
    }

    #[Test]
    #[DataProvider([self::class, 'codecs'])]
    public function brokerReadsProducerBatch(Compressor $codec): void
    {
        Kafka::test(static function (Kafka $kafka) use ($codec) {
            $topic = $kafka->topic(configs: ['compression.type' => $codec instanceof Compressor\Gzip ? 'lz4' : 'gzip']);
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic, compressor: $codec));
            $producer->produceSync(new Producer\Record('recompressed'));

            $records = $kafka->consume($kafka->directConsumer($topic), count: 1);
            Assert::same(array_column($records, 'value'), ['recompressed']);
        });
    }

    #[Test]
    #[DataProvider([self::class, 'codecs'])]
    public function limitsProducerBatch(Compressor $codec): void
    {
        Kafka::test(static function (Kafka $kafka) use ($codec) {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic, compressor: $codec));
            $value = str_repeat('x', 1024);
            $producer->produceSync(new Producer\Record($value));

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(maxDecompressedBytes: 2048));
            Assert::same(array_column($kafka->consume($consumer, count: 1), 'value'), [$value]);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(maxDecompressedBytes: 512));
            $error = thrown(static fn() => iterator_to_array($consumer->consume()));
            Assert::instanceOf($error, DecompressedSizeExceeded::class);
            Assert::same($error->codec, $codec->codec());
            Assert::same($error->limit, 512);
            Assert::instanceOf(thrown($consumer->consume(...)), ConsumerClosed::class);
        });
    }

    #[Test]
    public function readsXerialAndRawSnappyInOnePartition(): void
    {
        Kafka::test(static function (Kafka $kafka) {
            // Kafka recompresses the plain batch and keeps the batch already marked as Snappy.
            $topic = $kafka->topic(configs: ['compression.type' => 'snappy']);
            $kafka->producer()->produceSync(new Producer\Record('xerial', topic: $topic));
            $producer = $kafka->producer(new Producer\Config(compressor: new Compressor\Snappy()));
            $producer->produceSync(new Producer\Record('raw', topic: $topic));

            $records = $kafka->consume($kafka->directConsumer($topic), count: 2);
            Assert::same(array_column($records, 'value'), ['xerial', 'raw']);
        });
    }
}
