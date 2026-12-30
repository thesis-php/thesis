<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Ramsey\Uuid\Uuid;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Kafka\Exception\ConnectionClosed;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Producer\Internal\Protocol\RecordBatch;
use Thesis\Kafka\Protocol\Generated\AlterClientQuotasRequest;
use Thesis\Kafka\Protocol\Generated\AlterClientQuotasRequest\EntryData;
use Thesis\Kafka\Protocol\Generated\ApiKey;
use Thesis\Kafka\Protocol\Generated\ProduceRequest;
use Thesis\Kafka\Protocol\Generated\ProduceRequest\TopicProduceData;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Kafka\Internal\shouldThrottle;
use function Thesis\Time\ms;

final readonly class ThrottlingTest
{
    #[Test]
    #[DataSet([ApiKey::Produce, 6])]
    #[DataSet([ApiKey::Fetch, 8])]
    #[DataSet([ApiKey::Metadata, 6])]
    #[DataSet([ApiKey::ApiVersions, 2])]
    #[DataSet([ApiKey::JoinGroup, 3])]
    #[DataSet([ApiKey::OffsetCommit, 4])]
    #[DataSet([ApiKey::InitProducerId, 1])]
    public function olderVersionsAlreadyDelayedTheResponse(ApiKey $key, int $firstVersion): void
    {
        Assert::false(shouldThrottle($key, $firstVersion - 1));
        Assert::true(shouldThrottle($key, $firstVersion));
    }

    #[Test]
    public function newApisThrottleFromVersionZero(): void
    {
        Assert::true(shouldThrottle(ApiKey::AlterClientQuotas, 0));
    }

    #[Test]
    public function quotaDelaysNewWritesAndKeepsTheConnectionAfterTimeout(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka, Group $group): void {
            $topic = $kafka->topic();
            $proxy = $kafka->brokerProxy();
            $client = new Client(new Config([$proxy->endpoint], clientId: $topic));
            $client->start($group);

            try {
                self::quota($kafka->client, $topic, remove: false);
                $request = self::produce($topic);
                $kafka
                    ->poll(static fn() => $client->request($request)->throttleTimeMs)
                    ->expecting('a produce throttle of at least 500 ms')
                    ->until(static fn(int $delay) => $delay >= 500)
                ;

                $bytes = $proxy->requestBytes;
                Assert::null(timeoutOr(ms(50), static fn() => $client->request($request)));
                $error = thrown(static fn() => $client->request($request, timeout: ms(50)));
                Assert::instanceOf($error, RequestTimedOut::class);
                Assert::same($proxy->requestBytes, $bytes);

                // Metadata uses a different connection to the same broker.
                $metadata = $client->request(Kafka::metadataRequest(), timeout: ms(300));
                Assert::same($metadata->errorCode, 0);

                $accepted = $proxy->accepted;
                $response = $client->request($request);
                Assert::same($response->responses[0]->partitionResponses[0]->errorCode ?? null, 0);
                Assert::same($proxy->accepted, $accepted);

                Assert::int($response->throttleTimeMs)->greaterThan(500);
                $waiting = $group->task(static fn() => thrown(static fn() => $client->request($request)));
                delay(ms(50));
                Assert::false($waiting->isDone);
                $client->stop();
                Assert::instanceOf(timeout(ms(300), $waiting->await(...)), ConnectionClosed::class);
            } finally {
                $client->stop();
                self::quota($kafka->client, $topic, remove: true);
            }
        });
    }

    private static function quota(Client $client, string $clientId, bool $remove): void
    {
        $response = $client->request(new AlterClientQuotasRequest(
            entries: [new EntryData(
                entity: [new EntryData\EntityData('client-id', $clientId)],
                ops: [new EntryData\OpData('producer_byte_rate', 1000, $remove)],
            )],
            validateOnly: false,
        ));

        Assert::same(array_column($response->entries, 'errorCode'), [0]);
    }

    private static function produce(string $topic): ProduceRequest
    {
        // Exceed the default ten one-second quota windows in one request.
        $batch = new RecordBatch(Compressor\None::Compressor);
        $record = new Producer\Record(str_repeat('x', 12_000));
        $batch->append($record, RecordBatch::recordOverhead($record));

        return new ProduceRequest(
            transactionalId: null,
            acks: 1,
            timeoutMs: 5000,
            topicData: [new TopicProduceData(
                name: $topic,
                topicId: Uuid::fromString(Uuid::NIL),
                partitionData: [new TopicProduceData\PartitionProduceData(0, $batch->encode())],
            )],
        );
    }
}
