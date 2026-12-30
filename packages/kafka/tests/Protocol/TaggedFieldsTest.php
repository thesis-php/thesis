<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Ramsey\Uuid\Uuid;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Kafka\Protocol\Generated\FetchRequest;
use Thesis\Kafka\Protocol\Generated\FetchRequest\FetchTopic\FetchPartition;
use Thesis\Kafka\Protocol\Generated\FetchRequest\ReplicaState;

final readonly class TaggedFieldsTest
{
    #[Test]
    public function fetchOmitsDefaultPartitionTags(): void
    {
        $writer = new Writer();
        $partition = new FetchPartition(0, -1, 0, -1, -1, 65_536, Uuid::fromString(Uuid::NIL), PHP_INT_MAX);
        $partition->encode($writer, 18);

        // 32 fixed bytes followed by a zero tag count.
        Assert::same(\count($writer), 33);
        $reader = new Reader((string) $writer);
        $decoded = FetchPartition::decode($reader, 18);
        Assert::same($decoded->replicaDirectoryId->toString(), Uuid::NIL);
        Assert::same($decoded->highWatermark, PHP_INT_MAX);
        Assert::same($reader->remaining(), 0);
    }

    #[Test]
    public function fetchKeepsNonDefaultAndUnknownTags(): void
    {
        $writer = new Writer();
        $id = Uuid::uuid4();
        $partition = new FetchPartition(0, -1, 0, -1, -1, 65_536, $id, 0, new UnknownTags([5 => 'x']));
        $partition->encode($writer, 18);

        $decoded = FetchPartition::decode(new Reader((string) $writer), 18);
        Assert::same($decoded->replicaDirectoryId->toString(), $id->toString());
        Assert::same($decoded->highWatermark, 0);
        Assert::same($decoded->unknownTags[5], 'x');
    }

    #[Test]
    public function unknownTagsKeepAnOtherwiseDefaultStructOnTheWire(): void
    {
        $default = new ReplicaState(-1, -1);
        Assert::count(self::fetchTags($default), 0);
        Assert::count(self::fetchTags(new ReplicaState(3, -1)), 1);

        $state = new ReplicaState(-1, -1, new UnknownTags([4 => 'data']));
        $tags = self::fetchTags($state);
        $decoded = ReplicaState::decode(new Reader($tags[1] ?? throw new \LogicException()), 15);
        Assert::same($decoded->unknownTags[4], 'data');
    }

    #[Test]
    public function knownTagIsReservedEvenWhenItsValueIsTheDefault(): void
    {
        $partition = new FetchPartition(
            partition: 0,
            currentLeaderEpoch: -1,
            fetchOffset: 0,
            lastFetchedEpoch: -1,
            logStartOffset: -1,
            partitionMaxBytes: 65_536,
            replicaDirectoryId: Uuid::fromString(Uuid::NIL),
            highWatermark: PHP_INT_MAX,
            unknownTags: new UnknownTags([0 => 'x']),
        );
        Expect::exception(\UnexpectedValueException::class);
        $partition->encode(new Writer(), 18);
    }

    private static function fetchTags(ReplicaState $state): UnknownTags
    {
        $request = new FetchRequest(null, -1, $state, 0, 1, 65_536, 0, 0, -1, [], [], '');
        $writer = new Writer();
        $request->encode($writer, 15);
        $reader = new Reader((string) $writer);
        // Five int32s, isolation level and three empty compact fields.
        $reader->reset(5 * 4 + 1 + 3);

        return $reader->readTaggedFields();
    }
}
