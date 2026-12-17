# Kafka roadmap

[Fixes](#fixes) · [Performance](#performance) · [Features](#features) · [Before release](#before-release) ·
[Deferred work](#deferred-work) · [Audit notes](#audit-notes)

[`thesis/kafka`](../packages/kafka/README.md) moved from amphp to thesis/async in the
[monorepo](../agents/imports.md). Task numbers come from the old repository's `0.1.x` journal.
They identify tasks across the move. The transaction tasks build on each other in the order shown below.

## Fixes

| Task | What to check |
| --- | --- |
| [037 Mutation testing](#037-mutation-testing-on-clean-brokers) | Timed-out mutants leave topics behind and distort the mutation score. |
| [009 Offset commits](#009-topic-ids-in-offset-commit) | A broker that uses topic IDs rejects commits with a nil ID. |
| [023 Group membership](#023-group-membership) | Static members cannot join. A brief coordinator outage stops the consumer. |
| [024 Compression](#024-compression-codecs) | Snappy and LZ4 framing, compatibility tests and a decompression limit. |
| [025 Client ID](#025-send-the-client-id) | The request header still sends a null client ID after the port. |
| [028 Endpoint matching](#028-compare-the-port-of-an-endpoint) | The ported client still compares only the host. |
| [029 Record timestamps](#029-timestamp-of-logappendtime-records) | Report the broker time and timestamp type for LogAppendTime. |
| [030 Protocol errors](#030-errors-lost-by-errorsfor) | Preserve top-level Metadata errors and errors from unlisted responses. |
| [031 Library exceptions](#031-library-exceptions-in-place-of-generic-ones) | Translate generic exceptions at the API boundary. |
| [041 Controller requests](#041-requests-that-go-to-the-controller) | Investigate routing to the controller. |
| [042 Connections and metadata](#042-connection-and-metadata-leftovers) | Check map growth, request deadlines and other audit findings. |
| [044 Idempotent producer](#044-limits-of-the-idempotent-sequence-and-epoch) | Test sequence wraparound and the epoch limit. |
| [045 Fetch and rebalancing](#045-fetch-at-a-rebalance-and-partition-order) | Check rebalance delays and partition starvation. |

## Performance

- [026 Write and read performance](#026-write-and-read-performance) covers repeated encoding, per-record work,
  batch copies and small socket reads.
- [027 One Produce request per broker](#027-one-produce-request-per-broker) would batch partitions on the same
  broker into a single request per linger interval.

## Features

[Compression codecs](#024-compression-codecs) need interoperability with the Java client and a configurable
limit for decompressed batches.

For exactly-once processing, implement the following steps in order. Each builds on the previous steps.

1. [003 Transactional producer](#003-transactional-producer) adds begin, commit and abort for both protocol versions.
2. [004 Transaction errors and fencing](#004-transaction-errors-and-fencing) distinguishes retries, aborts and fatal errors.
3. [005 Read committed consumer](#005-read-committed-consumer) filters out records from aborted transactions.
4. [006 Consumer offsets in a transaction](#006-consumer-offsets-in-a-transaction) commits offsets with produced records.
5. [007 Transact session](#007-transact-session) coordinates consumption, transformation and production across rebalances.

## Before release

The original journal gave these tasks titles only. Earlier tasks left the following requirements.

- **032 TLS tests.** No test covers TLS. The connection tasks (015) left TLS out. TLS is `Thesis\Net\ClientTls`
  in `Config::$tls` now, so the tests need a broker with a TLS listener in `compose.yaml`.
- **033 Broker throttling.** Client quotas and what the client does with the throttle time of a response.
  Task 025 left it here: quotas by client id need the client id first.
- **034 Consumer position and partition selection.** A seek, a search of an offset by a timestamp, the choice of
  partitions, and a way for the user to skip a bad record or a batch over the decompression limit (019, 020,
  024 and 029 left these here).
- **035 New partitions of a topic.** A rebalance of the group when a topic gets new partitions or is deleted
  (019 left it here and to 023).
- **036 Release preparation.** No details in the journal.

## Deferred work

These were not part of `0.1.x`. They have no active task numbers.

- Share groups (KIP-932). Needs a broker that supports them. The generator fix for the null marker of a nullable
  struct is done.
- The new consumer group protocol (KIP-848).
- Cooperative rebalancing (KIP-429). `Consumer\RebalanceProtocol::Cooperative` exists, but the join code does not
  support it: see the unverified findings of [023](#023-group-membership).
- Metrics: local metrics for the user, and client telemetry for the broker (KIP-714).
- SASL OAUTHBEARER. Kerberos (GSSAPI) is not planned.
- A typed admin client. Today there is only `Client::request()`.
- Fetch sessions (KIP-227).
- Fetch from the closest replica (KIP-392). The rack id is always empty today.
- Protection from a stuck handler. A consumer whose handler never returns keeps its partitions forever, because
  the heartbeat runs in the background. There is no `max.poll.interval` equivalent.
- Rebootstrap when all known broker addresses changed (KIP-899).
- Error codes after 133 (it was task 043). `Protocol\ErrorCode` ends at `ShareSessionLimitReached` (133), as
  `Errors.java` of Kafka 4.2.0 does. Kafka trunk (commit `10d514e6`) has codes up to 145. No released broker
  sends them and their names can still change, while `ErrorCode` is `@api`. A client that gets one reports
  `UnknownServerError`. One of them is retriable in Kafka and would not be retried:
  `MIRROR_CONFIG_NOT_AVAILABLE` (144). Add the codes when a Kafka release has them, together with the schemas of
  that release. `tests/Protocol/ErrorCodeTest.php` has the fixed list of retriable errors and must get the new ones.
- Two-phase commit (KIP-939), named by task 003 as out of scope.

## Reading the plans

- The audit on 2026-11-25 covered the old code. Nobody reproduced a finding against a broker,
  unless its text says "seen on a broker". "Confidence" is the auditor's confidence in the mechanism, not in how
  often the failure happens.
- The code moved and was rewritten, so the audit's line numbers are dropped. A finding names a class or a method
  of the old code. Before a task starts, check each of its findings against the current code: the rewrite may
  have closed it.
- The rule stays: first write an integration test that fails, then fix. If a bug cannot be reproduced through
  the public API, do not fix it blindly. Write it down instead.
- The old API had `Amp\Cancellation` parameters and returned an `Amp\Future` per record. Now a caller bounds
  a call with `timeout()`, `Producer::produce()` returns an `Async\Awaitable` of the result of a record,
  and `produceSync()` waits for it. The plans below are written for the new API. "Decide again" marks what the old decision does not answer.
- An agreed API that took a `TimeSpan` takes a `Time\Duration` now (`agents/php-api.md`).

The generator is `packages/kafka/codegen/`, the schemas are `packages/kafka/codegen/schemas/messages/`,
the tests are `packages/kafka/tests/`, and the brokers are services of the root `compose.yaml`.

## 037 Mutation testing on clean brokers

Mutation testing must always measure on clean brokers. `packages/kafka/package.php` has `mutationTesting: false`
today, because `make infect` does not start the brokers. This task belongs to the change that turns it on.

What the older repository saw after five runs of Infection in a row on the same brokers:

- About 29,000 partition directories on each of `kafka-1`, `kafka-2` and `kafka-3`. The broker data is inside
  the containers (`/tmp/kafka-logs`) and lives until the containers are removed.
- `kafka-1` died with `OutOfMemoryError: Java heap space` and then failed its healthcheck on restart.
- The checks failed next: first the start of the services, then a test with `UnknownTopic`.
- The test suite took 250 s. After the brokers were created again it took 18 s.

Why the topics stay: a killed mutant is a failed test. The test kit deletes the topics of a failed test. But
a mutant killed by a timeout is a killed process: no code of the test runs after that, so no cleanup in the tests
can help.

The mutation score of the older repository was measured on these dirty brokers and is wrong: about 1830 mutants,
228 to 361 timed out and 268 to 495 skipped per run, MSI 58 to 64%. Infection counts a timed out mutant as killed.
Without the timeouts the MSI was about 33 to 35%. The old threshold (`minCoveredMsi` 55) came from that measurement.

Decisions agreed in the older repository:

- The mutation run always creates the test brokers again before Infection starts. It does not ask and has no
  switch. All data in the local test brokers is lost on every run. `make test` and `make check` do not touch
  the brokers.
- Measure again on clean brokers: three full runs in a row. The threshold is a few points below the lowest MSI.
  The new threshold is the measured level, also when it is lower than 55. Fewer timeouts can mean a lower MSI.
  This corrects a wrong measurement, it does not weaken a check.
- The Infection timeout and the number of threads are not changed. The report shows how many mutants are still
  timed out or skipped on clean brokers. If there are many, it is a new task, planned from these numbers.
- No mutants are killed in this task, and the tests do not change.
- The report has the three MSI values and a table for each area (hand-written protocol code, connection and
  cluster, producer, consumer, the rest): mutants, killed, escaped, timed out, skipped, and the duration.

Check after the three runs: all brokers are healthy, no broker log has `OutOfMemoryError`, and the tests pass
right after, without removing the containers.

Decide again: how this fits the monorepo, where `make infect` is shared by all packages and its score has
another threshold. Out of scope then: consumer groups that tests leave on the brokers, the heap size and other
broker settings in `compose.yaml`.

## Consumer fixes

### 009 Topic ids in offset commit

`GroupConsumer\OffsetCommitter` falls back to a nil topic id when the topic is not in the metadata. With a version
of OffsetCommit that addresses topics by id, the broker rejects the commit. The fallback is still in the code.
Produce already addresses a topic by its id where the version asks for it: follow that code.

### 023 Group membership

Findings of the audit:

- **Static membership cannot join.** `JoinController` never uses the member id from a successful `JoinGroup`
  response. A static member then syncs with an empty id. No test uses `groupInstanceId`. Confidence: high on the
  code, medium-high on the broker behaviour.
- **A short coordinator outage kills the consumer.** `Coordinator::request()` makes five attempts, which take
  about 1.5 s. The session timeout is 45 s. Confidence: medium-high. Finished tasks left to this task: how many
  attempts a group request has, a consumer that survives a short outage of the coordinator, and `FencedInstanceID`.
- Unverified: `JoinController::join()` loops without a wait or a limit on `RebalanceInProgress`.
- Unverified: `doJoin()` never calls `ClassicGroupBalancer::memberMetadata()`, so a cooperative balancer cannot
  work.
- Unverified: offsets are resolved before the heartbeat starts (`GroupSession`).
- A difference from Java: range and round-robin do not sort static members by instance id first.

Found later, while other tasks were implemented:

- Seen on a broker: JoinGroup and SyncGroup use their own connection (`Connection\Kind::Group`). It is idle
  between rebalances. When it is half-open, the next JoinGroup waits the rebalance timeout plus the request
  timeout, the coordinator removes the member, and the member joins again with a new member id. The wait is
  bounded, but the member is still removed.
- From the code: the member id from `MemberIdRequired` stays inside `JoinController::join()`. When `close()` ends
  the first join, `GroupConsumer::run()` still has an empty member id and sends no LeaveGroup. The broker keeps
  the member until its session timeout ends.
- From the code, then confirmed on a broker: `Coordinator::request()` calls `discover()` outside the `try` of its
  attempt loop. A failed FindCoordinator (a timeout, a closed connection) leaves `request()` at once and is not
  retried. On a silent broker a group request ends after about 2 request timeouts, not after 5 attempts
  (`GroupCommitTest::closeWithAutocommitIsBounded` showed the timing).
- Two callers that find the coordinator at the same time both sent FindCoordinator in the older code, after its
  shared future was removed. No test covers two callers: the test kit cannot hold a FindCoordinator request at
  a known moment. Shared work is an `Async\Once` now: check whether the coordinator discovery is one.
- From a run of Infection on `GroupConsumer`: the mutant that removes the early `return` of
  `GroupConsumer::leaveGroup()` escapes. No test checks that a static member (`groupInstanceId`) sends no
  LeaveGroup.

### 029 Timestamp of LogAppendTime records

**Wrong timestamp for `LogAppendTime` batches.** `Consumer\Internal\Protocol\RecordBatch::decode()` sets the time
of every record to `firstTimestamp` plus the delta of the record. `Internal\Protocol\Record\Attributes` parses the
timestamp type of the batch into the internal enum `Internal\Protocol\Record\TimestampType`, and nothing reads it.
Confidence: high. Still open.

With `message.timestamp.type=LogAppendTime` the broker sets this attribute and writes its own time into
`maxTimestamp` of the batch. It does not rewrite the time of each record. So every record of such a batch has the
time `maxTimestamp`. Today such a record reports the time that the producer sent, which the broker has replaced.
Other clients show the type of the time: the Java client with `ConsumerRecord::timestampType()`, the Go clients
(franz-go, confluent-kafka-go) with a timestamp type of the record.

Decisions, agreed with the developer:

- A new `@api` enum `Thesis\Kafka\Consumer\TimestampType` with the cases `CreateTime` and `LogAppendTime`.
- `Consumer\Record` gets a new public property `$timestampType` of this enum. It is the last parameter of the
  constructor and has the default `TimestampType::CreateTime`, so code that creates a `Consumer\Record` today
  still works.
- A record of a batch with `LogAppendTime` has `$timestamp` equal to `maxTimestamp` of the batch and
  `$timestampType` `LogAppendTime`. Every record of one batch has the same time.
- A record of a batch with `CreateTime` has the time as today and `$timestampType` `CreateTime`.
- The doc of `Consumer\Record::$timestamp` says which time it is for each type. `README.md` names the new
  property where it describes a record, or gets one sentence about the timestamp and its type.
- Whether the internal enum stays or the public one replaces it is the choice of the implementer.

Tests. `Producer\Record` has an optional `$timestamp`, so a test can send a record with an old time. The kit
creates the topic: `$kafka->topic(configs: ['message.timestamp.type' => 'LogAppendTime'])`.

- Log append time: a producer sends two records in one batch with an old timestamp, for example one hour ago.
  A consumer reads them. Both have the type `LogAppendTime` and the same timestamp, and this timestamp is not
  older than the start of the test.
- Create time: a topic with the default config. A producer sends two records with two different old timestamps.
  A consumer reads them. Each has the type `CreateTime` and its own timestamp.

Out of scope: the message formats before v2, which the client does not read (`UnsupportedMessageFormat`).
A producer that asks for the type of the time of a topic. A search of an offset by a timestamp (034).

### 045 Fetch at a rebalance and partition order

- Seen on a broker: a Fetch that is cancelled at a rebalance still holds its connection on the broker until
  `Consumer\Config::$maxWait` ends (5 s by default). The next Fetch of the member waits behind it on the same
  connection. Every rebalance is delayed by up to `maxWait`. The rewrite does not change the mechanism:
  a pipelined request cannot be taken back (`packages/kafka/AGENTS.md`).
- Unverified, from the code: `Fetcher::createFetchRequest()` always sends the partitions in the same order. When
  an answer is cut at `Consumer\Config::$maxBytes`, the last partitions can starve. The Java client rotates the
  order.

### Findings without a task

Finished tasks wrote these down and fixed none of them. None was seen on a broker.

- `commitRecords()` with a record of an earlier generation, for a partition that the member lost and owns again,
  can move the offset back. A `Consumer\Record` does not know its generation.
- The autocommit timer does not wait for its last commit. Commits run one after another
  (`OffsetCommitter::commit()`), so each tick of the timer adds one more waiting commit while the coordinator is
  slow. They end with the consumer or with their own time limits.
- `Consumer\Internal\Protocol\RecordBatch::decode()` does not check the batch length. The task about fetch errors
  did not plan it: no test could show it, because the kit had no broker that answers a Fetch with garbage.

## Client, protocol and producer fixes

### 025 Send the client id

**`Config::$clientId` is never sent.** The request header of every request is built with `clientId: null`
(in the older code `Internal\Connection\WriteBuffer::write()`, now `Internal\Connection`). Nothing else reads
the property. Broker quotas, request logs and metrics by client id do not work. Confidence: high. Still open.

Decisions:

- Every request has the client id: also ApiVersions, the SASL requests and the requests of every kind of
  connection.
- The value is `Config::$clientId`, unchanged. It is never null, because the property is a `non-empty-string`.
- No `@api` signature changes.
- `README.md` gets one sentence where it shows how a client is created: what the client id is and that the broker
  sees it.

Tests. The broker shows the client id of a group member: `DescribeGroupsResponse` has `clientId` in
`DescribedGroup\DescribedGroupMember`. The kit's `groupMembers($groupId)` sends DescribeGroups and returns only
the member ids, and `createClient()` has no parameter for the client id.

- Client id of a group member: a client with its own client id creates a group consumer and reads a record.
  DescribeGroups for the group shows a member with this client id.
- Default client id: the same with the default config. The member has the default client id of `Config`, not an
  empty string.

Out of scope: the rack id of a consumer and client telemetry (deferred), quotas and throttling (033).

### 028 Compare the port of an endpoint

**`Endpoint::matches()` compares only the host.** Its one caller is `Internal\Cluster::discover()`: for each
broker of a metadata answer it keeps the existing `Cluster\Broker` when the endpoint matches, and closes and
replaces it when it does not. A broker that keeps its node id and host but changes its port is still called on
the old port. Confidence: high on the code. A rare event. Still open.

Decisions:

- `matches()` returns true only when the host and the port are both equal. The signature does not change. This
  change of the behaviour of an `@api` method is agreed with the developer.
- The host is compared as today: as a string, without a lookup and without a change of the letter case.
- `matches()` gets a doc comment that says what it compares. `Cluster::discover()` keeps its logic.

Tests. No broker of the test cluster changes its port while it runs, so an integration test cannot show the
wrong call. `Endpoint` is public API, so its test calls `matches()` directly: same host and port (true), same
host and other port (false), other host and same port (false). A client still keeps its connections after
a metadata refresh that reports the same brokers.

### 030 Errors lost by `Errors::for()`

- **The top-level error of Metadata is lost.** `Protocol\Errors::fromMetadata()` reads only the topic and
  partition codes. A Metadata v13 response with a top-level error gives "Kafka request failed with 0 protocol
  error(s)". Confidence: high.
- **Responses that are not in the list report no errors.** The `match` of `Errors::for()` ends with
  `default => []`. Examples: DeleteRecords, OffsetForLeaderEpoch, ConsumerGroupHeartbeat, DescribeTopicPartitions.
- `fromFetch()` reports an empty topic name for versions that carry only the topic id.

### 031 Library exceptions in place of generic ones

No generic exception may reach the user (`packages/kafka/AGENTS.md`, "Errors"). When the task starts, check every
generic `throw` in `src/` outside of `src/Protocol/Generated/`. Known places:

- The producer: `\LogicException` "No producer record topic and no default" (`AsyncProducer`), and
  `\LogicException` when the codec of a batch does not match (`Producer\Internal\Protocol\RecordBatch`).
  In the older code the first one also reached the user through the failed future of a record of a bulk call.
- The consumer: the `\LogicException` of `AssignmentConsumer` that the audit named is gone from the current code.
  `\UnexpectedValueException` in two places, found from the code and not seen on a broker:
  - `GroupConsumer\OffsetResolver::extract()` throws it for a topic id that it does not know.
  - A read of a `TopicPartition\Map` with a partition that is not in it throws it. `FetchCycle::resolve()` reads
    the answer of `OffsetLister::list()` this way after a reset. If a ListOffsets answer leaves out a partition
    that was asked for, the exception stops the consumer and leaves `consume()`. A correct broker answers for
    every partition.
- The protocol: `Reader::peek()` throws a bare `\OutOfBoundsException`. `Writer::writeString()` does not guard
  the limit of 32,767 bytes of a string (the older code had only an `assert`).
- `Endpoint::fromString()` throws `\UnexpectedValueException` (task 028 left it here).
- Seen in the current code and not named by the audit: `\UnexpectedValueException` in `JoinController` when no
  balancer has the chosen protocol name, and `\LogicException` in `Client` for a wrong order of `start()` and
  `stop()`. Decide for each whether it is a misuse of the API or a failure that the user can get.

The older repository also had to decide whether a timeout of a direct consumer's setup reaches the user as
`Amp\CancelledException` or as a library exception. The rewrite answers it: a time limit ends with
`Exception\RequestTimedOut`, and `Cancelled` leaves a call only when the caller itself is cancelled. What is left:
check that the `@throws` of `Consumer::consume()` says so.

### 041 Requests that go to the controller

The journal has only the title, without findings. The task that named it (the metadata timer) left "routing of
requests to the controller" out of its scope. The current `Internal\Cluster::request()` already sends a request
whose API key needs the controller listener to the controller, and `Exception\NoAvailableController` exists.
Start with an audit of that path: which requests go there, and what happens when the controller moves or is
being elected (`NotController`).

### 044 Limits of the idempotent sequence and epoch

No integration test can reach these limits, so the task first needs a decision on how to test them. Both were
only seen in the code.

- **The sequence does not wrap at the int32 maximum.** The idempotent producer only adds to the sequence of
  a partition (in the older code `IdempotencyCoordinator::reserveSequence()`). After 2147483647 the Java client
  goes on with 0. A partition reaches the limit after 2^31 records of one producer.
- **The epoch has no upper limit.** The producer raises its epoch by one after each batch that failed for good.
  The epoch is an int16 on the wire. At 32767 the Java client asks for a new producer id with InitProducerId.

Related notes of the finished task about a failed batch, seen on a broker (Kafka 3.9 and 4.x):

- A broker accepts a higher epoch of a known producer id with sequence 0, without a request. With another
  sequence it answers `OutOfOrderSequenceNumber`. The old epoch then gets `InvalidProducerEpoch` on this partition.
- `DuplicateSequenceNumber` is treated as a failure. The Java client treats it as success. No test can get the
  error with one request in flight: a copy of one of the last five batches gets a success with the old offset,
  and an older copy gets `OutOfOrderSequenceNumber`. This was checked with raw requests. Check it again if an
  idempotent producer may have more than one request in flight.
- Kafka 3.9 accepts a first sequence that is not 0 from a producer id that has no state on the partition. This is
  not a bug of the client. A test of a sequence gap must first write a record to the partition.

## 024 Compression codecs

The client must read and write Snappy, LZ4 and Zstd batches in the formats that
Kafka and the Java client use, and tests must prove it on a broker. A consumer can limit the size of
a decompressed batch. The decisions were agreed with the developer in the older repository.

### Findings

- **Snappy cannot read batches of Java clients.** `Compressor\Snappy::decompress()` calls `snappy_uncompress()`,
  which reads one raw Snappy block. The Java client and the broker write the xerial framing. Confidence: high on
  the format, not run.
- **LZ4 uses the block format.** `Compressor\Lz4` calls `lz4_compress()` and `lz4_uncompress()`. Kafka needs the
  LZ4 frame format. Confidence: medium-high, not run.
- **No size limit on decompression.** A small compressed batch can take any amount of memory.
- **A failed codec gives a `TypeError`.** The helpers `Compressor\compress()` and `Compressor\decompress()`
  (`src/Compressor/api.php`) check only for an empty string. When the function of the extension returns `false`
  without a warning, the helper returns `false` from a function with the return type `string`.
- **No test runs these codecs.** The `php` image has `zlib` and no `snappy`, `lz4` or `zstd` extension. The only
  codec tests are `tests/Compressor/NoneTest.php` and `RegistryTest.php`. `FetchFailureTest` uses `Gzip`.
  `Lz4.php` has two `@phpstan-ignore function.notFound` comments because of the missing extension.
- Unverified: a Java producer writes Zstd frames in a stream, so the frame header has no content size. Old
  versions of the extension reject such frames. Nobody checked whether `zstd_uncompress()` reads one.

### Context

- Each codec implements the `@api` interface `Thesis\Kafka\Compressor`: `codec()`, `compress(string $data): string`,
  `decompress(string $data): string`.
- The xerial framing: a header (the magic bytes `\x82SNAPPY\x00`, a version and a compatible version, 4 bytes
  each), then blocks. Each block is a 4-byte big-endian length and a raw Snappy block. Other clients (librdkafka,
  the Go clients) write one raw block, and the Java client reads it.
  See [snappy-java](https://github.com/xerial/snappy-java).
- Kafka uses the [LZ4 frame format](https://github.com/lz4/lz4/blob/dev/doc/lz4_Frame_format.md) for record batches
  of the current format (magic 2). The extension `kjdev/php-ext-lz4` has `lz4_compress_frame()` and
  `lz4_uncompress_frame()`. `lz4_uncompress_frame()` has no size limit.
- The extension `kjdev/php-ext-zstd` also has an incremental API: `zstd_uncompress_init()` and
  `zstd_uncompress_add()`.
- A consumer decompresses in `Consumer\Internal\Protocol\RecordBatch::decode()` with the codec from
  `Consumer\Config::$decompressors`. A producer compresses in `Producer\Internal\Protocol\RecordBatch` with
  `Producer\Config::$compressor`. An exception of the decoding stops the consumer: `consume()` throws it, and the
  consumer is closed.
- The broker can play a Java client in a test. A topic has the config `compression.type`. With `snappy`, `lz4` or
  `zstd` the broker writes every batch again with its own (Java) codec, so a consumer gets the format of Java.
  When the topic's codec differs from the producer's codec, the broker must first read the producer's batch with
  its own codec, so a wrong format of the producer fails. The test kit creates such a topic:
  `$kafka->topic(configs: ['compression.type' => 'lz4'])`.
- The record batch in the [Kafka protocol guide](https://kafka.apache.org/documentation/#recordbatch).

### Decisions

- The tests get a PHP image with the three extensions: one image for the tests, PHPStan, the other tools and CI.
  In the older repository this was a `Dockerfile` that starts from `ghcr.io/phpyh/php` and installs `snappy`,
  `lz4` and `zstd` with `install-php-extensions`, built by the `php` service of `compose.yaml`. Decide again for
  the monorepo: its `php` service is shared by every package and runs each supported PHP version.
- Remove the two `@phpstan-ignore` comments from `Lz4.php`. Add no new ignore.
- Snappy: the producer writes one raw Snappy block, as today. The consumer reads both forms: data that starts
  with the xerial header is read block by block, everything else is read as one raw block.
- LZ4: the producer writes the LZ4 frame format and the consumer reads it. `Lz4::supported()` returns true only
  when the extension has the frame functions. When it does not, the constructor throws
  `Exception\MissingExtension`, as for a missing extension.
- Zstd: the consumer reads a frame without a content size. If the plain function of the extension cannot read it,
  use the incremental API.
- Gzip keeps its format.
- A function of an extension that fails in any way (a warning, `false`, an empty result) gives
  `Exception\CompressionFailed`. No `\TypeError` reaches the user.
- The limit is a new public property `Consumer\Config::$maxDecompressedBytes` (`?positive-int`, a constructor
  parameter with the same name). The default is `null`: no limit, as today and as in the Java client.
- `Compressor::decompress()` changes to `decompress(string $data, ?int $maxBytes = null): string`, with
  `@param ?positive-int $maxBytes` (null means no limit). This change of an `@api` interface is agreed. Every
  codec of the library follows it, also `None`. The `@api` helper `Compressor\decompress()` may change in the
  same way.
- A new `@api` class `Thesis\Kafka\Exception\DecompressedSizeExceeded` extends `Thesis\Kafka\Exception`. Its
  public readonly properties: `codec` (`Thesis\Kafka\Compressor\Codec`) and `limit` (`positive-int`).
- A batch whose decompressed size is over the limit throws `DecompressedSizeExceeded`. A batch of exactly the
  limit is read. For a consumer this is a fatal error, as every exception of the decoding.
- How strict the limit is:
  - Gzip, Snappy and Zstd must stop before or while they decompress. They must not build the whole output first.
    `gzdecode()` has a length parameter, a Snappy block starts with its length, Zstd has the incremental API.
  - LZ4: the extension cannot stop early, so a check after the decompression is accepted. Use the content size of
    the frame header when the frame has one. The doc of the config property states this difference.
- The limit is for the consumer only. `Producer\Config` and `Compressor::compress()` do not change.
- The manifest gets no new requirement. The extensions stay optional.
- `README.md` gets a section about compression: the codecs, the extension each one needs, and the limit.
  `examples/` gets a runnable script that produces and consumes with a codec. The instructions for agents say
  which extensions the `php` image has.

### Tests

Run each scenario for Snappy, LZ4 and Zstd, with a data provider. Gzip joins where the scenario says
"every codec".

- Reads the format of Java: a topic with `compression.type` of the codec. A producer without compression sends
  records. A consumer reads them with the same values. A raw Fetch is not needed: the broker config does the work.
- Writes a format that Java reads: a topic with `compression.type=gzip`. A producer with the codec sends records.
  The produce succeeds, and a consumer reads the same values. The broker has read the batch with its own codec to
  write it again.
- Round trip without the broker's help: a topic with the default `compression.type` (`producer`). A producer with
  the codec sends records, a consumer reads the same values. Every codec.
- Large batch: the same as "Reads the format of Java" with a batch of several megabytes of data that compresses
  well, so the frame has many blocks. Every record is read.
- Snappy reads both forms: one consumer reads a topic with `compression.type=producer` that has a batch written
  by the broker (xerial) and a batch written by our producer (raw block).
- Limit stops the consumer: a batch that is larger than `maxDecompressedBytes` after decompression. `consume()`
  throws `DecompressedSizeExceeded` with the codec and the limit. The next `consume()` throws `ConsumerClosed`.
  Every codec.
- Limit lets a smaller batch pass: the same records with a limit above their size are read. Every codec.
- No limit by default: a consumer with the default config reads the large batch.
- Missing codec: the existing `FetchFailureTest` passes.
- The other existing tests pass. `tests/Compressor/RegistryTest.php` may change where it depends on which
  extensions the image has.

### Out of scope

- The old message formats (magic 0 and 1) and the old LZ4 framing of Kafka for them. The client does not read
  these formats.
- Compression levels and other options of the codecs. A limit for the producer.
- A way to skip a batch that is over the limit (task 034).
- The length check of `RecordBatch::decode()`: see [consumer findings](#findings-without-a-task).

## Performance investigation

The old journal recorded only audit findings for tasks 026 and 027.
The design is still open. A change justified by speed needs a benchmark
(`agents/benchmarks.md`).

The findings were read from the code of the older repository and not measured. The producer, the consumer and
the connection were rewritten since, so check each finding against the current code first.

What the older repository did measure, as a scale for the rest: a varint read that copied the rest of the buffer
made decoding quadratic. `Record::decode` on records of about 120 bytes took 0.009 s for 1,000 records, 0.28 s
for 10,000 and 17.75 s for 40,000 (4.85 MB). A consumer needed about 9 s for 40,000 records in one batch while
`Records::add()` rebuilt its array for every record, and 0.13 s after the fix. Both are fixed.

### 026 Write and read performance

The producer:

- **A batch is encoded again on every attempt.** In the older code `BatchProducer` built the Produce request,
  with the encoded batch, inside the attempt loop.
- **Per-record overhead.** `AsyncProducer` built loggers for each record. `recordOverhead()` ran twice for
  a record. `TopicProducer::flush()` rebuilt its array of futures with a spread: there are no futures now, check
  what `flush()` collects.

The consumer:

- **Extra copies of each fetched batch.** `Consumer\Internal\Protocol\RecordBatch` reads the batch, peeks at it
  for the CRC, and reads it again. `Fetcher` runs an `array_filter` on every batch.

The connection:

- **Socket reads use 8192-byte chunks.** A 1 MiB response needs about 128 wake-ups of the reader, and the frame
  is copied twice (`Connection`, `Connection\ReadBuffer`).
- **The whole request is copied to add 4 bytes.** The older `Connection\WriteBuffer` built the request and then
  copied it to put the length in front.

The generator:

- **Known tagged fields are always encoded.** Kafka omits a tagged field that has its default value. The generated
  code writes it. This is a change of `codegen/` and of every generated class.

The tests:

- `Kafka::consume()` of the test kit (`tests/Testing/Kafka.php`) rebuilds its array of records with a spread on
  every batch. It is quadratic in the number of batches. Still in the code.

### 027 One Produce request per broker

In the older code `BatchProducer` always built a Produce request with one topic and one partition. N partitions
on one broker mean N requests per linger interval. The Java client sends one request per broker with every ready
batch of that broker.

What to keep in mind when this is planned:

- The producer sends one request at a time for a partition. `Producer\Config::$maxInflightProduceRequest` is 1 by
  default, and a transactional producer will require 1 (task 003).
- A request with several partitions gets an error for each partition. The retry of one partition must not send
  the batches of the other partitions again. The idempotent producer gives every batch its sequence numbers,
  and a batch that is sent twice is a duplicate only for the broker's last five batches of the partition
  ([task 044](#044-limits-of-the-idempotent-sequence-and-epoch)).
- An older finding, fixed since, is the risk to avoid: one slow partition blocked the routing of the batches of
  all other partitions.

## Transactions and exactly-once processing

The developer agreed to these designs in the older repository. Run every scenario on both Kafka 3.9 and Kafka 4.x.

### 003 Transactional producer

A producer writes records in a transaction: it opens the transaction, produces, then commits or aborts. Committed
records become visible to `ReadCommitted` consumers all at once. This is the base for exactly-once processing.

#### Context

- The idempotent producer already gets a producer id and an epoch from the broker and keeps a sequence for each
  partition (`Producer\Internal\IdempotencyCoordinator`).
- The record batch already carries the producer id, the epoch and the attributes.
  `Internal\Protocol\Record\Attributes` has the `isTransactional` flag. It is never set today.
- The transaction coordinator is found like the group coordinator: the same `FindCoordinator` request with
  key type 1. The group consumer's `Coordinator` shows how to find a coordinator and retry requests to it.
- The requests are generated: `InitProducerIdRequest`, `AddPartitionsToTxnRequest`, `EndTxnRequest`. Read them
  and their schemas before use. `AddPartitionsToTxnRequest` has different fields for versions up to 3 and for
  version 4 and later. The generator already offers a client only the versions that the schema allows it.
- Two versions of the transaction protocol exist:
  - v1 (Kafka 3.9): the client sends `AddPartitionsToTxn` before the first record for a partition in a transaction.
  - v2 (Kafka 4.x, KIP-890): the broker adds partitions itself, and the `EndTxn` response returns a new producer
    epoch. The client must use this epoch for the next transaction.
- A `ReadCommitted` consumer gets records only up to the last stable offset, so records of an open transaction
  are not returned to it. The consumer does not filter aborted records yet (task 005).
- The plain idempotent producer raises its epoch on its own after a batch failed for good. A transactional
  producer bumps the epoch with a request to the transaction coordinator.
- [Kafka semantics](https://kafka.apache.org/documentation/#semantics),
  [KIP-98](https://cwiki.apache.org/confluence/display/KAFKA/KIP-98),
  [KIP-890](https://cwiki.apache.org/confluence/display/KAFKA/KIP-890).

#### What to do

The transactional producer is created with a transactional id. On the first use it finds the transaction
coordinator and gets its producer id and epoch for this transactional id. At this moment the broker fences
a producer with the same transactional id that started earlier.

Between `beginTransaction()` and `commitTransaction()` or `abortTransaction()` every produced batch is marked as
transactional. Commit and abort first wait until all records of the transaction are sent and acknowledged, then
end the transaction on the coordinator. The producer works with both versions of the transaction protocol.

This task covers the normal flow. Error handling beyond "the request failed, throw the error" is task 004.

#### Decisions

- `Thesis\Kafka\TransactionalProducer extends Producer` with `beginTransaction(): void`,
  `commitTransaction(): void`, `abortTransaction(): void`.
- `Client::createTransactionalProducer(string $transactionalId, Producer\Config $config = new Producer\Config(),
  ?Duration $transactionTimeout = null): TransactionalProducer`. The transactional id is a non-empty string.
  The default timeout is 60 seconds.
- The plain `Producer` interface and `Producer\Config` do not change.
- A transactional producer is always idempotent, also when the config has `idempotent: false`. The config must
  have `Acks::All` and `maxInflightProduceRequest: 1`. If not, the factory throws `Exception\InvalidConfiguration`.
- Producing outside of a transaction throws. It does not open a transaction. This applies to `produce()` and
  `produceSync()`.
- `beginTransaction()` when a transaction is open throws. `commitTransaction()` and `abortTransaction()` without
  an open transaction throw.
- `close()` with an open transaction aborts it, then closes the producer.
- `flush()` inside a transaction sends the buffered records. It does not end the transaction.
- The protocol version is chosen from what the broker reports, not from a config option.
- New exceptions extend `Thesis\Kafka\Exception` and live in `src/Exception/`.
- `README.md` gets a "Transactions" section and `examples/` gets a runnable script.
- Decide again on the task tree: which task `close()` and `Client::stop()` abort an open transaction in. A graceful
  step that must finish after its caller is cancelled runs under `shield()` (`packages/kafka/AGENTS.md`).

#### Tests

- Commit: begin, produce records to two partitions, commit. A `ReadCommitted` consumer reads all records.
- Open transaction is not visible: begin, produce, flush. A `ReadCommitted` consumer gets nothing. After commit
  it reads the records.
- Abort, then continue: begin, produce, abort. Begin, produce, commit. A `ReadUncommitted` consumer reads the
  records of both transactions. The second transaction commits without an error.
- Several transactions in a row on one producer, to different topics. All commit. On Kafka 4.x this proves that
  the new epoch from `EndTxn` is used.
- Producing outside of a transaction throws.
- `beginTransaction()` twice throws. `commitTransaction()` without begin throws.
- `close()` with an open transaction: a `ReadCommitted` consumer never reads its records, and a new producer
  with the same transactional id can begin and commit at once.
- The factory throws `InvalidConfiguration` for a config without `Acks::All`.
- The plain producer behaves as before: its tests pass without changes.

Out of scope: fencing, abortable and fatal errors, retries of transaction requests (004). Filtering of aborted
records in the consumer (005). Consumer offsets in a transaction (006). Two-phase commit (KIP-939).

### 004 Transaction errors and fencing

The transactional producer handles errors the way Kafka requires. After an error the user always knows which of
three things to do: nothing (the producer retried), abort the transaction, or stop using the producer.

#### Context

- `ErrorCode::retriable()` marks the codes that can be retried. `Protocol\Errors` collects the errors of
  a response. `Protocol\Error\TransactionError` exists.
- Transaction errors fall into three groups:
  - Retriable: the coordinator moved or is loading, or another operation of the same transaction is still running
    (`ConcurrentTransactions`). The request is sent again.
  - Abortable: the transaction cannot be committed, but the producer is fine after an abort. A failed produce
    inside a transaction is the usual case. Kafka 4.x also reports `TransactionAbortable`.
  - Fatal: the producer cannot be used any more. `ProducerFenced`, `InvalidProducerEpoch`,
    `TransactionalIDAuthorizationFailed` and others.
- Fencing: when a second producer starts with the same transactional id, the broker raises the epoch. The first
  producer gets a fatal error on its next transactional request or produce.
- [KIP-360](https://cwiki.apache.org/confluence/display/KAFKA/KIP-360) besides the links of task 003.

#### What to do

Sort every error that a transactional request or a produce in a transaction can return into one of the three
groups, and make the producer act on it.

- Retriable errors are retried inside the producer, within the limits that the producer already has for retries
  and timeouts.
- After an abortable error the transaction is marked as failed. Until the user aborts it, producing and
  `commitTransaction()` throw. After `abortTransaction()` the producer works again.
- After a fatal error the producer is dead. Every later call throws the same error, except `close()`.

#### Decisions

- The three groups are visible to the user through exception types. One type says "abort the transaction and
  continue", another says "this producer is dead". A fenced producer has its own exception type, because the user
  handles it differently: another instance took over.
- The exceptions carry the transactional id and the Kafka error code as public readonly properties.
- `commitTransaction()` on a failed transaction throws the abortable error. It does not abort by itself.
- `abortTransaction()` on a failed transaction succeeds and makes the producer usable again.
- `close()` never throws because of a failed or fenced transaction.
- A record keeps its own result when its transaction later aborts. An acknowledged record stays acknowledged:
  its awaitable or `produceSync()` has given `Produced`, and that result is not taken back. The record is just never visible
  to `ReadCommitted` consumers.
- Fencing is logged at warning level, once.
- No transaction error reaches the user as `\RuntimeException` or `\LogicException`.
- The "Transactions" section of `README.md` explains the three groups of errors and what to do in each case.

#### Tests

- Fencing on commit: producer A begins and produces. Producer B is created with the same transactional id and
  begins. A's commit throws the fenced exception. B commits without an error.
- Fencing on produce: the same, but A produces again after B started. The produce or the following commit throws
  the fenced exception.
- A dead producer stays dead: after the fenced exception, `beginTransaction()` throws the same exception.
  `close()` does not throw.
- Abortable error: the broker rejects a record inside a transaction (for example a record larger than the topic
  allows), and its awaitable throws the error (`produceSync()` throws it too). Commit throws the abortable exception. Abort succeeds. The next transaction
  on the same producer commits.
- Commit after an abortable error does not make any record of that transaction visible to a `ReadCommitted`
  consumer.

Out of scope: recovery from a fatal error inside the same producer object (an epoch bump on the client, KIP-360):
the user creates a new producer. Errors of consumer offsets in a transaction (006).

### 005 Read committed consumer

A bug fix: a consumer with `IsolationLevel::ReadCommitted` must never return records of aborted transactions.
Today it returns them. The option existed but did not filter. Depends on 003: its tests write with the
transactional producer.

#### Context

- The consumer sends `Consumer\Config::$isolationLevel` in the `Fetch` request. With `ReadCommitted` the broker
  returns records only up to the last stable offset, so records of open transactions do not arrive.
- Records of aborted transactions do arrive. The broker does not remove them. It returns a list of aborted
  transactions for each partition: `abortedTransactions` in the generated
  `FetchResponse\FetchableTopicResponse\PartitionData`. Each entry has a producer id and the first offset of
  the aborted transaction. The client must drop these records itself.
- A transaction ends in the log with a control batch. It holds a marker (commit or abort) for one producer id.
  `Consumer\Internal\Protocol\RecordBatch` detects control batches: it skips their records and does not read
  the marker inside.
- A batch has the `isTransactional` attribute. Batches of a plain or an idempotent producer do not have it and
  are never dropped.
- The Kafka protocol guide and [KIP-98](https://cwiki.apache.org/confluence/display/KAFKA/KIP-98) describe the
  filtering algorithm.

#### What to do

When the consumer reads with `ReadCommitted`, drop every transactional record that belongs to an aborted
transaction. The list of aborted transactions from the fetch response and the control batches in the log tell
where each aborted transaction starts and ends. The position of the consumer still moves past dropped records
and past control batches, so they are not fetched again. With `ReadUncommitted` nothing changes.

#### Decisions

- No public API changes. `IsolationLevel::ReadCommitted` starts to do what its name says.
- Filtering works for the direct consumer and for the group consumer.
- Committed offsets and the position include dropped records. An offset inside an aborted transaction is a valid
  place to continue from.
- Control batches are never returned to the user, with any isolation level.
- `README.md` describes `ReadCommitted` in the consumer section.

#### Tests

- Aborted records are hidden: one transaction is aborted, the next one is committed, both to one partition.
  A `ReadCommitted` consumer reads only the committed records. A `ReadUncommitted` consumer reads all of them.
  A direct consumer and a group consumer both pass this scenario.
- Mixed producers: a transactional producer aborts, and a plain producer writes to the same partition between
  its records. `ReadCommitted` returns all records of the plain producer and none of the aborted ones.
- Two transactional producers write to one partition at the same time. One commits, the other aborts.
  `ReadCommitted` returns only the records of the first one.
- Resume inside an aborted range: a group consumer commits an offset. The next records in the log belong to
  an aborted transaction followed by committed ones. A new consumer of the same group reads only the committed
  records and does not hang.
- The existing consumer tests pass without changes.

Out of scope: changes to the transactional producer. Exposing the last stable offset or the consumer lag.

### 006 Consumer offsets in a transaction

A transactional producer commits consumer group offsets as a part of its transaction. The offsets and the produced
records are then committed or aborted together. This step makes consume-transform-produce exactly-once.
Depends on 004 and 005.

#### Context

- The group consumer commits offsets on its own today, with `OffsetCommit` (`GroupConsumer\OffsetCommitter`).
  The public methods are `ConsumerSession::commitRecords()` and `commitUncommitted()`.
- In a transaction the flow is different. The producer tells the transaction coordinator that a group takes part
  (`AddOffsetsToTxnRequest`), then sends the offsets to the group coordinator (`TxnOffsetCommitRequest`).
  The offsets become visible only when the transaction commits.
- `TxnOffsetCommitRequest` carries the member id, the generation id and the group instance id of the consumer
  ([KIP-447](https://cwiki.apache.org/confluence/display/KAFKA/KIP-447)). With them the broker rejects offsets
  from a consumer that no longer owns the partitions.
- With the transaction protocol v2 (Kafka 4.x) the client does not send `AddOffsetsToTxn`: the broker adds the
  group itself.

#### What to do

Give the transactional producer a way to add the offsets of consumed records to the open transaction. The producer
needs to know which group consumer the records came from, because the commit must carry the current membership
of that consumer. The committed offset for a partition is the offset of the last given record plus one, as in
`commitRecords()`. If the consumer lost its partitions or its generation changed, the broker rejects the offsets.

#### Decisions

- One new method on `TransactionalProducer` that takes the consumer and the records, for example
  `commitOffsets(Consumer $consumer, Consumer\Record|array $records): void`. The implementer may adjust the name
  and the parameter order to match the code around, and reports the final signature.
- The method works only inside an open transaction. Outside of one it throws.
- The method works only with a group consumer. With a direct consumer it throws `Exception\InvalidConfiguration`.
- The method can be called several times in one transaction. For one partition the highest offset wins.
- Offsets sent this way are not committed again by `commitUncommitted()` or by autocommit after the transaction
  commits.
- After an abort the consumer is not moved back. The user decides what to do with the records it already has.
  Task 007 builds the safe flow on top.
- An offset commit rejected because of a rebalance is an abortable error of task 004, not a fatal one.
- The "Transactions" section of `README.md` shows the method.

#### Tests

- Commit: a group consumer reads records, the producer writes results and adds the offsets, then commits. A new
  consumer of the same group starts after the committed records. A `ReadCommitted` consumer of the output topic
  reads the results.
- Abort: the same, but the transaction aborts. A new consumer of the same group reads the input records again.
  The output has no visible results.
- Outside of a transaction the method throws.
- With a direct consumer the method throws `InvalidConfiguration`.
- Stale member: the consumer loses its partitions to a second member of the group before the offsets are added.
  The transaction fails with an abortable error, and nothing is committed.

Out of scope: the session that handles rebalances for the user (007). Committing offsets of a group without
a consumer object (by group id and raw offsets).

### 007 Transact session

One object for the consume-transform-produce loop with exactly-once semantics. It reads committed records from
a group, writes results in a transaction, and commits the consumer offsets in the same transaction. It keeps the
loop correct when the group rebalances. franz-go calls this
[`GroupTransactSession`](https://pkg.go.dev/github.com/twmb/franz-go/pkg/kgo#GroupTransactSession).
Depends on 006.

#### Context

- The problem: between consuming a record and committing the transaction, the group can rebalance and give the
  partition to another member. That member starts from the last committed offset and processes the same records.
  If the first member then commits its transaction, the results are written twice.
- The group consumer knows when its assignment changes: `GroupConsumer` compares the old and the new assignment.
- The broker rejects a transactional offset commit from a member with an old generation (KIP-447). The session
  must not rely on this alone: a rebalance can finish after the offsets were accepted and before the transaction
  ends.

#### What to do

The session owns one group consumer and one transactional producer. The user consumes records through it, opens
a transaction, produces results through it, and ends the transaction with a commit or an abort.

- On commit the session adds the offsets of all records it returned since the last ended transaction, then
  commits. If the consumer lost any partition since those records were returned, the session aborts instead and
  tells the user that nothing was committed.
- After an abort, by the user or because of a rebalance, the session moves the consumer back to the last
  committed offsets of the partitions it still owns. The records are then consumed again, by this member or by
  the new owner.

#### Decisions

- `Client::createTransactSession(string|array $topics, string $transactionalId, Consumer\Config $consumer,
  Producer\Config $producer = new Producer\Config()): TransactSession`.
- `Thesis\Kafka\TransactSession` has:
  - `consume(...)`: the same parameters and result as `Consumer::consume()`;
  - `begin(): void`;
  - the producing methods of `Producer` with the same parameters and results (`produce()`, `produceSync()`);
  - `commit(): bool`: `true` if the transaction and the offsets were committed, `false` if the session had to
    abort because of a rebalance;
  - `abort(): void`;
  - `close(): void`.
- The consumer config must have a group, `IsolationLevel::ReadCommitted`, and autocommit off. If not, the factory
  throws `Exception\InvalidConfiguration`. Nothing is changed silently.
- The producer config follows the rules of task 003.
- `commit()` returns `false` only for a rebalance. Other errors are thrown, with the exception types of task 004.
- Producing outside of `begin()` ... `commit()`/`abort()` throws.
- `close()` aborts an open transaction, then closes the producer and the consumer.
- The session does not expose `commitRecords()` or `commitUncommitted()`. Offsets are committed only by `commit()`.
- A handler-style API on top of the session (like `Client::consume()`) is not part of this task.
- `README.md` gets a section for the session and `examples/` gets a runnable script.

#### Tests

- Exactly once, one member: N input records are consumed, each produces one output record, transactions are
  committed in small groups. The output topic has exactly N records for a `ReadCommitted` consumer, and a new
  member of the group has nothing left to read.
- Abort replays: a transaction is aborted. `consume()` returns the same input records again. After they are
  processed and committed, the output has each result once.
- Rebalance during a transaction: member A consumes and begins. Member B joins the same group and gets a part of
  the partitions. A's `commit()` returns `false`. After both members process everything, the output has each
  result exactly once. This scenario must pass ten times in a row.
- A wrong consumer config (no group, `ReadUncommitted`, autocommit on) makes the factory throw
  `InvalidConfiguration`. One case for each.
- `close()` with an open transaction leaves no visible output and no committed offsets.

Out of scope: the cooperative rebalance protocol, the new consumer group protocol (KIP-848) and share groups.

## Audit notes

### 042 Connection and metadata leftovers

Found while the cluster and connection tasks were implemented. No task covered them.

- **Requests without a client time limit.** In the older code Fetch, ListOffsets and two metadata requests of
  the group consumer (the lookup in `JoinController::balance()` and the refresh in the `UnknownBroker` branch of
  `Coordinator::request()`) ran without a limit, so a half-open connection was not detected for them. Now every
  request goes through `Cluster::request()` with a `RequestLimit`. Check that these four paths do.
- **`Cluster::$topicAnswers` only grows.** `Internal\Cluster` keeps the number of the last metadata answer for
  every topic name it ever saw, also for deleted topics. A client that works with many short-lived topics leaks
  memory slowly. Still in the code.
- **`Metadata::$loadedAtMs` is written and never read.**
- **An old connection removes a new one.** `Broker` removes a connection from its list by kind, not by identity,
  and clears the opening slot by kind. Confidence: medium. It could not be reproduced: a new connection of a kind
  is made only after the old one was removed. Left as it is.
- Unverified: if the connection is already closed when `onClose()` is registered in `Broker`, the closed
  connection stays in use. A `sessionLifetimeMs` of 0 on re-authentication makes every request re-authenticate.
  An IPv6 advertised host without brackets breaks `Endpoint::fromString()`.
- Unverified: a stale leader id can point to a broker that `Cluster::discover()` removed, which gives
  `UnknownBroker`.
- **A scenario of the test kit that ran out of time keeps running.** `tests/Testing/Setup.php` stops waiting for
  the closure and cleans up, but the closure stays in the event loop until the process ends. It can disturb the
  next tests of the run. Decide again on the task tree: a scenario that runs as a task can be cancelled.
- The log record `topic metadata error` of `Cluster::createMetadataSnapshot()` has the raw number of the response
  in `errorCode`, and the name of the error from the enum. For a code that the enum does not have, the two do not
  match. Harmless.
- Seen on a broker once, not checked in the code: `Internal\Cluster::close()` did not end a metadata lookup that
  waited for a connection to a silent broker. The scenario: a direct consumer behind a proxy after
  `$proxy->silence()`, a request timeout of 10 s, `close()` during the setup. The lookup was still waiting 5 s
  after `close()`. It looked like a request that waits for a connection that is still opening does not see the
  close of the cluster.
- A cost of the half-open rule, seen on a broker: a connection that went silent after it answered once is not
  closed by the first request timeout, because something was read after that timeout started. The next request
  on it waits one more request timeout, and only then the connection is closed.

### Named by a finished task, planned nowhere

Finished tasks left these out of their scope and gave them to no task. Decide for each whether it becomes a plan:

- Producer: a total time limit for the delivery of a record (a delivery timeout). A memory limit for buffered
  records (`buffer.memory` of the Java client). More than one request in flight for an idempotent producer.
  Sending a batch again with new numbers after `OutOfOrderSequenceNumber` or `UnknownProducerID`, as the Java
  client does. A new producer id after a broker error that names the producer id.
- Consumer: commits of a direct consumer. `ConsumerSubscription::join()` from inside the handler.
- Client: validation of `Config` values.
- Generator: nullable structs in tagged fields (the generator throws for one). Mutation testing of the generator.
- Tests: the whole suite against Kafka 4.x (only chosen tests run on it). A public test kit: the kit in `src/`
  with a README and examples, and a public way to send a request to a chosen broker. Consumer groups that tests
  leave on the brokers. Two flaky tests seen in the old repository:
  `ProducerTest::fullBatchBypassesLingerAndResolvesImmediately` and
  `PlainSaslReauthenticationTest::closesConnectionIfExpiredSessionBypassesRefresh`.

### Checked by the audit and found correct

Do not audit these again without a reason:

- Murmur2 matches the Java client. Record encoding, zigzag varints, null key and value, headers, negative
  timestamp deltas, the CRC range, CRC32C.
- Sticky rotation of the partitioners. A record larger than `batchSize` is sent alone.
- The wrap of the correlation id. No double completion of a request.
- The attempt count and the backoff of `Retry\Operation`.
- The SCRAM and PLAIN exchanges, session expiry.
- Fixed-width integers, compact lengths, nullable markers of strings, bytes and arrays, the UUID byte order,
  the order of tagged fields, the versions of the request header.
- The fields of JoinGroup, SyncGroup, Heartbeat, LeaveGroup, FindCoordinator and OffsetFetch in every version.
- A committed offset is the last offset plus one, with the leader epoch.
- Range and round-robin match the Java assignors for uneven partition counts.
- Offsets after compaction, empty batches and control batches. A resume in the middle of a batch.
