<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Thesis\Kafka\Protocol\Generated\OffsetForLeaderEpochResponse\OffsetForLeaderTopicResult;
use Thesis\Kafka\Protocol\Generated\OffsetForLeaderEpochResponse\OffsetForLeaderTopicResult\EpochEndOffset;

/**
 * @api
 * @template-implements \IteratorAggregate<array-key, Error>
 */
final readonly class Errors implements
    \IteratorAggregate,
    \Countable,
    \Stringable
{
    /**
     * Collects the errors of a response at every level: the response, its topics, partitions, groups and so on.
     */
    public static function for(Generated\Response $response): self
    {
        $errors = match (true) {
            $response instanceof Generated\MetadataResponse,
            $response instanceof Generated\DescribeTopicPartitionsResponse => self::fromMetadata($response),
            $response instanceof Generated\CreateTopicsResponse => self::fromCreateTopics($response),
            $response instanceof Generated\DeleteTopicsResponse => self::fromDeleteTopics($response),
            $response instanceof Generated\CreatePartitionsResponse => self::fromCreatePartitions($response),
            $response instanceof Generated\ProduceResponse => self::fromProduce($response),
            $response instanceof Generated\FetchResponse => self::fromFetch($response),
            $response instanceof Generated\DeleteRecordsResponse,
            $response instanceof Generated\OffsetForLeaderEpochResponse,
            $response instanceof Generated\ListOffsetsResponse => self::fromPartitionResults($response),
            $response instanceof Generated\OffsetCommitResponse => self::fromOffsetCommit($response),
            $response instanceof Generated\OffsetFetchResponse => self::fromOffsetFetch($response),
            $response instanceof Generated\OffsetDeleteResponse => self::fromOffsetDelete($response),
            $response instanceof Generated\AlterPartitionReassignmentsResponse => self::fromReassignments($response),
            $response instanceof Generated\ListPartitionReassignmentsResponse => self::fromTopLevelMessage($response),
            $response instanceof Generated\ElectLeadersResponse => self::fromElectLeaders($response),
            $response instanceof Generated\JoinGroupResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\SyncGroupResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\HeartbeatResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\LeaveGroupResponse => self::fromLeaveGroup($response),
            $response instanceof Generated\DescribeGroupsResponse => self::fromDescribeGroups($response),
            $response instanceof Generated\ListGroupsResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\DeleteGroupsResponse => self::fromDeleteGroups($response),
            $response instanceof Generated\FindCoordinatorResponse => self::fromFindCoordinator($response),
            $response instanceof Generated\DescribeClusterResponse => self::fromTopLevelMessage($response),
            $response instanceof Generated\ApiVersionsResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\SaslHandshakeResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\SaslAuthenticateResponse => self::fromTopLevelMessage($response),
            $response instanceof Generated\InitProducerIdResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\EndTxnResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\AddPartitionsToTxnResponse => self::fromAddPartitionsToTxn($response),
            $response instanceof Generated\AddOffsetsToTxnResponse => self::fromTopLevel($response->errorCode),
            $response instanceof Generated\TxnOffsetCommitResponse => self::fromTxnOffsetCommit($response),
            $response instanceof Generated\AlterConfigsResponse => self::fromAlterConfigs($response),
            $response instanceof Generated\IncrementalAlterConfigsResponse => self::fromIncrementalConfigs($response),
            $response instanceof Generated\DescribeConfigsResponse => self::fromDescribeConfigs($response),
            $response instanceof Generated\CreateAclsResponse => self::fromCreateAcls($response),
            $response instanceof Generated\DeleteAclsResponse => self::fromDeleteAcls($response),
            $response instanceof Generated\DescribeAclsResponse => self::fromTopLevelMessage($response),
            $response instanceof Generated\DescribeProducersResponse => self::fromDescribeProducers($response),
            $response instanceof Generated\DescribeTransactionsResponse => self::fromDescribeTransactions($response),
            $response instanceof Generated\ListTransactionsResponse => self::fromTopLevel($response->errorCode),
            default => self::fromStruct($response),
        };

        return new self($errors);
    }

    /**
     * @param list<Error> $errors
     */
    public function __construct(
        public array $errors = [],
    ) {}

    public function empty(): bool
    {
        return $this->errors === [];
    }

    /**
     * @no-named-arguments
     */
    public function has(ErrorCode ...$errors): bool
    {
        return array_any($this->errors, static fn(Error $error) => \in_array($error->code(), $errors, true));
    }

    /**
     * @return list<Error>
     */
    public function ofCode(ErrorCode $code): array
    {
        return array_values(array_filter(
            $this->errors,
            static fn(Error $error) => $error->code() === $code,
        ));
    }

    public function count(): int
    {
        return \count($this->errors);
    }

    public function getIterator(): \Traversable
    {
        yield from $this->errors;
    }

    public function __toString(): string
    {
        $message = \sprintf(
            'Kafka request failed with %d protocol error(s):',
            \count($this->errors),
        );

        foreach ($this->errors as $error) {
            $message .= PHP_EOL . PHP_EOL . $error::class;
            $message .= " [{$error->code()->message()}]: {$error->message()}";
        }

        return $message;
    }

    /**
     * @return list<Error>
     */
    private static function fromTopLevel(int $errorCode, ?string $errorMessage = null): array
    {
        $errors = [];

        $code = self::code($errorCode);

        if ($code !== ErrorCode::None) {
            $errors[] = new Error\TopLevelError($code, $errorMessage);
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromTopLevelMessage(
        Generated\DescribeAclsResponse
        |Generated\DescribeClusterResponse
        |Generated\ListPartitionReassignmentsResponse
        |Generated\SaslAuthenticateResponse $response,
    ): array {
        return self::fromTopLevel($response->errorCode, $response->errorMessage);
    }

    /**
     * @return list<Error>
     */
    private static function fromMetadata(
        Generated\MetadataResponse|Generated\DescribeTopicPartitionsResponse $response,
    ): array {
        $errors = self::fromTopLevel($response->errorCode ?? 0);

        foreach ($response->topics as $topic) {
            $name = $topic->name ?? $topic->topicId->toString();
            $code = self::code($topic->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\TopicError($name, $code);
            }

            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError($name, $partition->partitionIndex, $code);
                }
            }
        }

        return $errors;
    }

    /**
     * For responses without a dedicated mapper, follow the generated structs and lists of structs.
     * Keep the broker's error code and message even when we have no more specific error type.
     *
     * @return list<Error>
     */
    private static function fromStruct(Decodable $struct): array
    {
        $fields = get_object_vars($struct);
        $code = $fields['errorCode'] ?? 0;
        $message = $fields['errorMessage'] ?? null;
        $errors = self::fromTopLevel(\is_int($code) ? $code : 0, \is_string($message) ? $message : null);

        if ($struct instanceof Generated\ShareFetchResponse\ShareFetchableTopicResponse\PartitionData) {
            array_push($errors, ...self::fromTopLevel($struct->acknowledgeErrorCode, $struct->acknowledgeErrorMessage));
        }

        foreach ($fields as $value) {
            if ($value instanceof Decodable) {
                array_push($errors, ...self::fromStruct($value));
            } elseif (\is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Decodable) {
                        array_push($errors, ...self::fromStruct($item));
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromCreateTopics(Generated\CreateTopicsResponse $response): array
    {
        $errors = [];

        foreach ($response->topics as $topic) {
            $code = self::code($topic->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\TopicError(
                    topic: $topic->name,
                    code: $code,
                    message: $topic->errorMessage,
                );
            }

            if ($topic->topicConfigErrorCode !== 0) {
                $errors[] = new Error\TopicError($topic->name, self::code($topic->topicConfigErrorCode));
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDeleteTopics(Generated\DeleteTopicsResponse $response): array
    {
        $errors = [];

        foreach ($response->responses as $topic) {
            $code = self::code($topic->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\TopicError(
                    topic: $topic->name ?? '<unknown>',
                    code: $code,
                    message: $topic->errorMessage,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromCreatePartitions(Generated\CreatePartitionsResponse $response): array
    {
        $errors = [];

        foreach ($response->results as $topic) {
            $code = self::code($topic->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\TopicError(
                    topic: $topic->name,
                    code: $code,
                    message: $topic->errorMessage,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromProduce(Generated\ProduceResponse $response): array
    {
        $errors = [];

        foreach ($response->responses as $topic) {
            foreach ($topic->partitionResponses as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name !== '' ? $topic->name : $topic->topicId->toString(),
                        partition: $partition->index,
                        code: $code,
                        message: $partition->errorMessage,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromFetch(Generated\FetchResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode);

        foreach ($response->responses as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->topic !== '' ? $topic->topic : $topic->topicId->toString(),
                        partition: $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromPartitionResults(
        Generated\ListOffsetsResponse|Generated\DeleteRecordsResponse|Generated\OffsetForLeaderEpochResponse $response,
    ): array {
        $errors = [];

        foreach ($response->topics as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic instanceof OffsetForLeaderTopicResult
                            ? $topic->topic
                            : $topic->name,
                        partition: $partition instanceof EpochEndOffset
                            ? $partition->partition
                            : $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromOffsetCommit(Generated\OffsetCommitResponse $response): array
    {
        $errors = [];

        foreach ($response->topics as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name !== '' ? $topic->name : $topic->topicId->toString(),
                        partition: $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromOffsetFetch(Generated\OffsetFetchResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode);

        foreach ($response->topics as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name,
                        partition: $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        foreach ($response->groups as $group) {
            $code = self::code($group->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\GroupError($group->groupId, $code);
            }

            foreach ($group->topics as $topic) {
                foreach ($topic->partitions as $partition) {
                    $code = self::code($partition->errorCode);

                    if ($code !== ErrorCode::None) {
                        $errors[] = new Error\PartitionError(
                            topic: $topic->name !== '' ? $topic->name : $topic->topicId->toString(),
                            partition: $partition->partitionIndex,
                            code: $code,
                        );
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromOffsetDelete(Generated\OffsetDeleteResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode);

        foreach ($response->topics as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name,
                        partition: $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromReassignments(Generated\AlterPartitionReassignmentsResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode, $response->errorMessage);

        foreach ($response->responses as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name,
                        partition: $partition->partitionIndex,
                        code: $code,
                        message: $partition->errorMessage,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromElectLeaders(Generated\ElectLeadersResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode);

        foreach ($response->replicaElectionResults as $topic) {
            foreach ($topic->partitionResult as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->topic,
                        partition: $partition->partitionId,
                        code: $code,
                        message: $partition->errorMessage,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromLeaveGroup(Generated\LeaveGroupResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode);

        foreach ($response->members as $member) {
            $code = self::code($member->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\MemberError(
                    groupId: '<unknown>',
                    memberId: $member->memberId,
                    code: $code,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDescribeGroups(Generated\DescribeGroupsResponse $response): array
    {
        $errors = [];

        foreach ($response->groups as $group) {
            $code = self::code($group->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\GroupError(
                    groupId: $group->groupId,
                    code: $code,
                    message: $group->errorMessage,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDeleteGroups(Generated\DeleteGroupsResponse $response): array
    {
        $errors = [];

        foreach ($response->results as $group) {
            $code = self::code($group->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\GroupError($group->groupId, $code);
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromAddPartitionsToTxn(Generated\AddPartitionsToTxnResponse $response): array
    {
        $errors = self::fromTopLevel($response->errorCode);

        foreach ($response->resultsByTransaction as $transaction) {
            foreach ($transaction->topicResults as $topic) {
                foreach ($topic->resultsByPartition as $partition) {
                    $code = self::code($partition->partitionErrorCode);

                    if ($code !== ErrorCode::None) {
                        $errors[] = new Error\PartitionError(
                            topic: $topic->name,
                            partition: $partition->partitionIndex,
                            code: $code,
                        );
                    }
                }
            }
        }

        foreach ($response->resultsByTopicV3AndBelow as $topic) {
            foreach ($topic->resultsByPartition as $partition) {
                $code = self::code($partition->partitionErrorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name,
                        partition: $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromTxnOffsetCommit(Generated\TxnOffsetCommitResponse $response): array
    {
        $errors = [];

        foreach ($response->topics as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name,
                        partition: $partition->partitionIndex,
                        code: $code,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromAlterConfigs(Generated\AlterConfigsResponse $response): array
    {
        $errors = [];

        foreach ($response->responses as $resource) {
            $code = self::code($resource->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\ConfigResourceError(
                    resourceType: $resource->resourceType,
                    resourceName: $resource->resourceName,
                    code: $code,
                    message: $resource->errorMessage,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromIncrementalConfigs(Generated\IncrementalAlterConfigsResponse $response): array
    {
        $errors = [];

        foreach ($response->responses as $resource) {
            $code = self::code($resource->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\ConfigResourceError(
                    resourceType: $resource->resourceType,
                    resourceName: $resource->resourceName,
                    code: $code,
                    message: $resource->errorMessage,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDescribeConfigs(Generated\DescribeConfigsResponse $response): array
    {
        $errors = [];

        foreach ($response->results as $resource) {
            $code = self::code($resource->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\ConfigResourceError(
                    resourceType: $resource->resourceType,
                    resourceName: $resource->resourceName,
                    code: $code,
                    message: $resource->errorMessage,
                );
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromCreateAcls(Generated\CreateAclsResponse $response): array
    {
        $errors = [];

        foreach ($response->results as $result) {
            $code = self::code($result->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\AclError($code, $result->errorMessage);
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDeleteAcls(Generated\DeleteAclsResponse $response): array
    {
        $errors = [];

        foreach ($response->filterResults as $result) {
            $code = self::code($result->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\AclError($code, $result->errorMessage);
            }

            foreach ($result->matchingAcls as $acl) {
                if ($acl->errorCode !== 0) {
                    $errors[] = new Error\AclError(self::code($acl->errorCode), $acl->errorMessage);
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDescribeProducers(Generated\DescribeProducersResponse $response): array
    {
        $errors = [];

        foreach ($response->topics as $topic) {
            foreach ($topic->partitions as $partition) {
                $code = self::code($partition->errorCode);

                if ($code !== ErrorCode::None) {
                    $errors[] = new Error\PartitionError(
                        topic: $topic->name,
                        partition: $partition->partitionIndex,
                        code: $code,
                        message: $partition->errorMessage,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromDescribeTransactions(Generated\DescribeTransactionsResponse $response): array
    {
        $errors = [];

        foreach ($response->transactionStates as $transaction) {
            $code = self::code($transaction->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\TransactionError($transaction->transactionalId, $code);
            }
        }

        return $errors;
    }

    /**
     * @return list<Error>
     */
    private static function fromFindCoordinator(Generated\FindCoordinatorResponse $response): array
    {
        $errors = [];

        $code = self::code($response->errorCode);

        if ($code !== ErrorCode::None) {
            $errors[] = new Error\TopLevelError($code, $response->errorMessage);
        }

        foreach ($response->coordinators as $coordinator) {
            $code = self::code($coordinator->errorCode);

            if ($code !== ErrorCode::None) {
                $errors[] = new Error\CoordinatorError(
                    nodeId: $coordinator->nodeId,
                    host: $coordinator->host,
                    port: $coordinator->port,
                    code: $code,
                    message: $coordinator->errorMessage,
                );
            }
        }

        return $errors;
    }

    private static function code(int $value): ErrorCode
    {
        return $value === 0 ? ErrorCode::None : ErrorCode::tryFrom($value) ?? ErrorCode::UnknownServerError;
    }
}
