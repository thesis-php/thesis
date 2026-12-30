<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Ramsey\Uuid\Uuid;
use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Protocol\Error\PartitionError;
use Thesis\Kafka\Protocol\Error\TopicError;
use Thesis\Kafka\Protocol\Error\TopLevelError;
use Thesis\Kafka\Protocol\Generated\AlterReplicaLogDirsResponse\AlterReplicaLogDirTopicResult;
use Thesis\Kafka\Protocol\Generated\DeleteRecordsResponse\DeleteRecordsTopicResult;
use Thesis\Kafka\Protocol\Generated\DescribeTopicPartitionsResponse\DescribeTopicPartitionsResponseTopic;
use Thesis\Kafka\Protocol\Generated\FetchResponse\FetchableTopicResponse;
use Thesis\Kafka\Protocol\Generated\FetchResponse\FetchableTopicResponse\PartitionData;
use Thesis\Kafka\Protocol\Generated\MetadataResponse\MetadataResponseTopic;
use Thesis\Kafka\Protocol\Generated\OffsetCommitResponse\OffsetCommitResponseTopic;
use Thesis\Kafka\Protocol\Generated\OffsetForLeaderEpochResponse\OffsetForLeaderTopicResult;

final readonly class ErrorsTest
{
    #[Test]
    public function metadataKeepsTopLevelAndTopicErrors(): void
    {
        $topic = new MetadataResponseTopic(
            errorCode: ErrorCode::UnknownTopicOrPartition->value,
            name: 'events',
            topicId: Uuid::uuid4(),
            isInternal: false,
            partitions: [],
            topicAuthorizedOperations: 0,
        );
        $response = new Generated\MetadataResponse(
            throttleTimeMs: 0,
            brokers: [],
            clusterId: null,
            controllerId: -1,
            topics: [$topic],
            clusterAuthorizedOperations: 0,
            errorCode: ErrorCode::InvalidRequest->value,
        );

        $errors = Errors::for($response);
        Assert::count($errors, 2);
        Assert::instanceOf($errors->errors[0] ?? null, TopLevelError::class);
        Assert::true($errors->has(ErrorCode::InvalidRequest));
        Assert::true($errors->has(ErrorCode::UnknownTopicOrPartition));
    }

    #[Test]
    public function fetchIdentifiesTopicByIdWhenTheNameIsAbsent(): void
    {
        $topicId = Uuid::uuid4();
        $partition = new PartitionData(
            partitionIndex: 2,
            errorCode: ErrorCode::NotLeaderForPartition->value,
            highWatermark: -1,
            lastStableOffset: -1,
            logStartOffset: -1,
            divergingEpoch: new PartitionData\EpochEndOffset(-1, -1),
            currentLeader: new PartitionData\LeaderIdAndEpoch(-1, -1),
            snapshotId: new PartitionData\SnapshotId(-1, -1),
            abortedTransactions: null,
            preferredReadReplica: -1,
            records: null,
        );
        $topic = new FetchableTopicResponse('', $topicId, [$partition]);
        $errors = Errors::for(new Generated\FetchResponse(0, 0, 0, [$topic], []));

        self::assertPartitionError($errors, $topicId->toString());
    }

    #[Test]
    public function collectsPartitionErrorsFromDeleteRecordsAndOffsetForLeaderEpoch(): void
    {
        $code = ErrorCode::NotLeaderForPartition->value;
        $delete = new DeleteRecordsTopicResult('events', [
            new DeleteRecordsTopicResult\DeleteRecordsPartitionResult(1, 0, 0),
            new DeleteRecordsTopicResult\DeleteRecordsPartitionResult(2, 0, $code),
        ]);
        $epoch = new OffsetForLeaderTopicResult('events', [
            new OffsetForLeaderTopicResult\EpochEndOffset($code, 2, -1, -1),
        ]);

        self::assertPartitionError(Errors::for(new Generated\DeleteRecordsResponse(0, [$delete])), 'events');
        self::assertPartitionError(Errors::for(new Generated\OffsetForLeaderEpochResponse(0, [$epoch])), 'events');
    }

    #[Test]
    public function preservesHeartbeatMessage(): void
    {
        $response = new Generated\ConsumerGroupHeartbeatResponse(
            throttleTimeMs: 0,
            errorCode: ErrorCode::UnknownMemberID->value,
            errorMessage: 'Member has left',
            memberId: null,
            memberEpoch: 0,
            heartbeatIntervalMs: 0,
            assignment: null,
        );

        $errors = Errors::for($response);
        Assert::true($errors->has(ErrorCode::UnknownMemberID));
        Assert::same(($errors->errors[0] ?? null)?->message(), 'Member has left');
    }

    #[Test]
    public function describeTopicPartitionsKeepsTopicError(): void
    {
        $topic = new DescribeTopicPartitionsResponseTopic(
            errorCode: ErrorCode::InvalidTopicException->value,
            name: 'invalid',
            topicId: Uuid::uuid4(),
            isInternal: false,
            partitions: [],
            topicAuthorizedOperations: 0,
        );
        $errors = Errors::for(new Generated\DescribeTopicPartitionsResponse(0, [$topic], null));
        $error = $errors->errors[0] ?? null;
        Assert::instanceOf($error, TopicError::class);
        Assert::same($error->topic, 'invalid');
    }

    #[Test]
    public function offsetCommitIdentifiesTopicByIdWhenTheNameIsAbsent(): void
    {
        $id = Uuid::uuid4();
        $code = ErrorCode::NotLeaderForPartition->value;
        $partition = new OffsetCommitResponseTopic\OffsetCommitResponsePartition(2, $code);
        $topic = new OffsetCommitResponseTopic('', $id, [$partition]);
        self::assertPartitionError(Errors::for(new Generated\OffsetCommitResponse(0, [$topic])), $id->toString());
    }

    #[Test]
    public function collectsNestedErrorsWithoutASpecializedMapper(): void
    {
        $topic = new AlterReplicaLogDirTopicResult('events', [
            new AlterReplicaLogDirTopicResult\AlterReplicaLogDirPartitionResult(0, 0),
            new AlterReplicaLogDirTopicResult\AlterReplicaLogDirPartitionResult(1, 32_767),
        ]);
        $errors = Errors::for(new Generated\AlterReplicaLogDirsResponse(0, [$topic]));

        Assert::count($errors, 1);
        Assert::true($errors->has(ErrorCode::UnknownServerError));
    }

    #[Test]
    public function createTopicsPreservesConfigErrors(): void
    {
        $topic = new Generated\CreateTopicsResponse\CreatableTopicResult(
            name: 'events',
            topicId: Uuid::uuid4(),
            errorCode: 0,
            errorMessage: null,
            topicConfigErrorCode: ErrorCode::TopicAuthorizationFailed->value,
            numPartitions: 1,
            replicationFactor: 1,
            configs: null,
        );
        $errors = Errors::for(new Generated\CreateTopicsResponse(0, [$topic]));

        Assert::true($errors->has(ErrorCode::TopicAuthorizationFailed));
    }

    #[Test]
    public function deleteAclsKeepsErrorsOfIndividualMatches(): void
    {
        $match = new Generated\DeleteAclsResponse\DeleteAclsFilterResult\DeleteAclsMatchingAcl(
            errorCode: ErrorCode::InvalidRequest->value,
            errorMessage: 'Invalid ACL',
            resourceType: 2,
            resourceName: 'events',
            patternType: 3,
            principal: 'User:test',
            host: '*',
            operation: 3,
            permissionType: 3,
        );
        $filter = new Generated\DeleteAclsResponse\DeleteAclsFilterResult(0, null, [$match]);
        $errors = Errors::for(new Generated\DeleteAclsResponse(0, [$filter]));

        Assert::true($errors->has(ErrorCode::InvalidRequest));
    }

    private static function assertPartitionError(Errors $errors, string $topic): void
    {
        Assert::count($errors, 1);
        $error = $errors->errors[0] ?? null;
        Assert::instanceOf($error, PartitionError::class);
        Assert::same($error->code(), ErrorCode::NotLeaderForPartition);
        Assert::same($error->topic, $topic);
        Assert::same($error->partition, 2);
    }
}
