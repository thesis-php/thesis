# thesis/kafka

Kafka client in pure PHP: it speaks the wire protocol itself. Uses `net` (the sockets), `async` (every wait,
the group of `Client::start()`, `agents/services.md`), `time`, `exceptionally` and `io` (its exceptions).
The API and the guarantees are in `README.md`. The package was moved from the older `thesis-php/kafka`,
which ran on amphp, and rewritten on the task tree (`agents/imports.md`).

## Layout

- `src/Protocol/Generated/` is generated from `codegen/schemas/messages/` (the JSON schemas of Apache Kafka)
  by `codegen/` (namespace `Thesis\Kafka\Generator`, a dev autoload of the root `monorepo.php`).
- `src/**/Internal/` is private. Public types are interfaces (`Producer`, `Consumer`), their implementations
  are internal.
- `tests/Testing/` is the test kit: every integration test runs its scenario through `Testing\Kafka`.
- `examples/` has a runnable script per user-facing feature.

## Invariants that must not be broken

### The task tree

- Every background task is a daemon of the group given to `Client::start()`: the readers of the connections,
  the metadata refresh, the senders of a producer, the fetch loops and the heartbeats of a consumer.
  Nothing is started with `async()` in the scope of a caller: it would die with that caller.
  `Client`, `Internal\Cluster`, the producer and the consumers get the `Group` in their constructor.
- A daemon never lets an exception escape: a failed child that nobody awaits cancels the client's group,
  and with it every producer and consumer. A daemon catches `Thesis\Kafka\Exception` (and what its callbacks
  may throw), gives it to the waiting callers through a `Deferred` and ends. `Cancelled` is not caught: it ends
  the daemon. `Deferred::fail()` rejects `Cancelled`, so a waiter gets a library exception instead
  (`ProducerClosed`, `ConsumerClosed`, `ConnectionClosed`).
- A component stops its daemons with `Task::cancel()` and joins them with `Internal\stopDaemon()`.
  Cancelling a daemon adds no failure to the group.
- A cancelled task cannot send a request, also under `shield()`: a request runs in `timeout()`, which starts
  a child task, and a cancelled owner rejects a new child (`packages/async/AGENTS.md`). So a graceful step
  with requests (a LeaveGroup, the last commit) runs in a shutdown daemon of the client's group that nobody
  cancels, and the caller of `close()` waits for it under `shield()`. Only steps without requests
  (joining daemons, closing connections) run under `shield()` in the caller.
- There is no cancellation token. A wait is cancelled with the task of its caller. A method that took
  an `Amp\Cancellation` in the older package takes none: the caller bounds it with `timeout()`.
  What a "closing" token ended is ended in one of two ways: the daemon is cancelled, or the callers wait
  on a `Deferred` that `close()` fails.
- Work shared by several callers (a connect, a topic lookup, a re-authentication, the producer id) is an
  `Async\Once` with `retryOnCancel: true`: the first caller runs it in its own task, the others wait. When that
  caller is cancelled, another waiting caller runs it again. A `Once` that failed is dropped, so the next
  call starts a new one: a `Once` keeps its failure.

### Requests and time limits

- Every request header carries `Config::$clientId`, including ApiVersions and SASL. A broker keeps its
  connections across a metadata refresh only when both the host string and port still match.
- Metadata advertises broker listeners. A key that also supports the controller listener can use a broker.
  KRaft brokers forward admin requests. On `NotController`, refresh metadata and try the listed controller
  once under the original deadline. A controller-only key has no route through these endpoints.
- Order metadata replies by request number, separately for the broker list and each topic. An older reply
  can still cover other topics. Keep a topic's number even after deletion while an older reply can arrive,
  then drop it so short-lived topics leave no history.
- Keep a handle to the handshake task so retiring a broker interrupts the shared connect for all waiters.
  Install the close handler before caching a connection. Its reader may already have stopped.
- OffsetCommit v10 sends topic IDs. Resolve missing metadata through `Cluster::topic()` before sending.
  The lookup can suspend, so check that the group membership still matches afterwards.

- `Internal\Cluster::request()` is the only way to send a request. It runs the request with its retries in
  `Internal\RequestLimit::run()`, `Config::$requestTimeout` by default, and throws `Exception\RequestTimedOut`
  (a `NetworkException`) when the limit ends. A caller that needs another limit passes `timeout:`.
  `Cancelled` leaves it only when the caller itself is cancelled.
- Only an expired `RequestLimit` closes a connection as half-open, and only if nothing was read from it since
  the limit started (`Connection::closeIfSilentSince()`). A cancelled caller proves nothing about the connection.
- A request is written by the task that calls `Connection::call()`. `Socket::write()` never interleaves writes.
  A caller cancelled before the write leaves the socket as it was. Cancelled half-way, it closes the socket
  (`net`): the broker has got half a request.
- A cancelled or timed out request only removes itself from `Connection::$pending`. Its response, if it still
  arrives, is dropped by the reader. A pipelined request cannot be taken back.
- The reader (`Connection::read()`) never waits for the application and never runs user code: it completes
  a `Deferred`.
- For KIP-219, check the decoded version with `shouldThrottle()`. Older brokers already delayed the reply.
  Keep the latest throttle deadline on the connection. Wait before checking SASL expiry and before attaching
  the connection to the request limit. A timeout while waiting for quota must not close a healthy socket.
  In tests check bytes at the proxy. The broker also pauses reads, so a slow reply alone proves nothing.
- Time inside is `int` nanoseconds of `Internal\nowNs()` (the loop clock, virtual in a test on virtual time),
  never `hrtime()` or `microtime()`: a deadline computed from another clock does not move with virtual time.
  Only record timestamps use the wall clock.

### Producer

- Share one linger deadline across topics. Separate timers released partitions in different ticks even
  when the records arrived within one interval. Cancel the timer when the last open batch leaves early.
- Keep queues, in-flight slots, sequences and retries per partition. Share only one attempt through
  `BrokerRequest`. Its first worker yields once to collect ready peers and detaches the request before
  waiting for the broker. Never queue another send behind that wait.
- A request can contain only one batch per topic and partition. Split pipelined sends and bound the combined
  size below Kafka's default 100 MiB request limit. A single batch still goes to the broker as supplied.
- Match Produce responses by topic name through v12 and by ID from v13, then by partition index.
  Test request counts at the proxy. The producer logs one attempt per batch even in a shared request.
- Before counting requests or disabling retries, write to each new partition. Kafka 3.9 can report
  a leader in metadata while writes still fail with `NOT_LEADER_FOR_PARTITION`.

### Idempotent producer

- Encode a released batch once, after reserving its sequence. Rebuild the request on retry because the
  leader and topic ID may change. Reuse the batch bytes so a retry never recompresses the records.
- Advance the partition sequence modulo 2^31, including when a batch crosses zero. Kafka 3.9 accepts a
  nonzero first sequence on a fresh partition. Write a record first when testing a sequence gap.
- After a permanent failure, raise the epoch only if the failed batch still has the current producer ID
  and epoch. At 32767 discard the ID and all sequences. Even a queued batch must obtain the new ID
  before its first send. Retries keep their original numbers.
- Revisit `DuplicateSequenceNumber` if a partition can have several idempotent requests in flight.
  With one, Kafka returned the original offset for copies of the last five batches and
  `OutOfOrderSequenceNumber` for older copies.

### Consumer positions

- Each assignment and each seek creates a new cursor for the partition. Fetch responses, buffered deliveries
  and autocommit check the same cursor. A seek drops pending progress for that partition and leaves commits
  already sent alone. Cancel a pending Fetch and close its connection so the next Fetch does not wait for
  `maxWait`. Leave a fetcher blocked on delivery alone since it may be delivering another partition.
- The decoder yields only records and throws on failure. Queue a decompression limit error as a separate
  `PartitionFailure` after earlier deliveries so the reader gets those batches first. Pause the cursor
  until seek or reassignment. Only a verified batch gives a safe next offset. A checksum failure ends the consumer.

### Consumer groups

- Track continuous ownership for explicit commits. A member can regain a partition after another member
  advanced its offset. Reject the old records even then, but keep records of retained partitions valid.
  Check every record after taking the commit lock, before grouping by partition. Use weak keys so tracking
  does not keep records alive.
- Wait for each periodic autocommit before starting the next interval. Spawning a task per tick would
  queue commits behind a slow coordinator.
- In rebalance tests, a member that must read after joining needs data in every partition it can get.
  Range sorts dynamic members by member ID, so join order does not determine the assignment.
- Keep the member ID from both `MemberIDRequired` and a successful join. A dynamic member can close
  while the coordinator holds its first join. A static member gets its ID on success and never sends
  LeaveGroup. Fencing ends the old member's session.
- The coordinator lookup and retries share the request's time budget. Invalidate only the `Once`
  that failed. A concurrent heartbeat or commit may already have found a replacement.
- Start heartbeats before resolving offsets. A rebalance cancels startup as well as fetching.
  The leader tracks every subscribed topic, even when no member owns a partition of it.
  Keep missing topics in the periodic refresh so a recreated topic can trigger a new assignment.
- Each group consumer owns a cluster. Close its Group connections after sync because they would sit idle
  until the next rebalance and could go half-open. Close Fetch connections after stopping the fetch loops.
  A broker can hold a cancelled Fetch for `maxWait`, delaying the next generation on that connection.
  Rotate the first partition per broker because a single partition can fill `maxBytes`.

### Compression

- The development and CI image includes zlib, snappy, lz4 and zstd. They stay optional at runtime.
  To check Java compatibility, set a topic's `compression.type` to a different codec from the producer's.
  Kafka must decode the batch and write it again. A round trip alone can hide a framing error.
- Write raw Snappy and read both raw and xerial blocks. Use LZ4 frame functions. The block functions
  failed in both directions against Kafka 3.9. Only LZ4 can need the full output before checking the limit,
  when the frame omits its content size.
- Bound Zstd input by block, since a small input chunk can contain many run-length blocks.
  A block produces at most 128 KiB. Check the Snappy limit across all blocks in the batch.

### Protocol

- Keep the frame length in the response buffer. A full-range substring shares its storage with the input.
  The correlation ID starts at byte 4 and the response body of ApiVersions at byte 8, also on fallback.
- Read the CRC payload once and decode from that bounded buffer. A malformed record must never consume
  bytes of the next batch. Keep record batch encoding and decoding linear (`make bench P=kafka`).
- Validate each offset delta against the batch bounds. The fetcher skips filtering when the batch starts
  at or after the requested position, so it relies on no record preceding the first offset.
- Omit known tags at their schema defaults. A nested struct with unknown tags still needs encoding.
  Check tag collisions even when the known value will be omitted.
- For `LogAppendTime`, use the batch's `maxTimestamp` for every record. The broker leaves the producer's
  timestamp deltas in place. Only `CreateTime` uses them.
- `Protocol\Errors::for()` keeps top-level errors alongside nested errors. Give responses a dedicated
  mapper when callers need structured context such as a topic and partition. The fallback scans generated
  fields for error codes and messages.

- To update the Apache Kafka schemas in `codegen/schemas/messages/`, run `make kafka-sync-schemas` for the
  latest stable release or `make kafka-sync-schemas KAFKA_VERSION=4.2.0` for a specific tag. The download
  leaves files absent from the release in place. Check for removed schemas before regenerating. Never edit
  the schemas by hand.
- Files in `src/Protocol/Generated/` are never edited by hand. After changing `codegen/` or updating the schemas,
  run `make kafka-generate`. It writes every file and deletes those no longer generated.
  The output passes PHP CS Fixer and Rector as it is, so a change of the generator is checked
  with `make fix P=kafka/src/Protocol/Generated`, which must change nothing. `codegen/Generator/Ast/Printer.php`
  puts the blank lines of the fixer and wraps a call with named arguments (`Ast::named()`) where a line would pass
  120 characters. A `@param` is written as `phpdoc_annotation_without_dot` leaves it. A field named like a variable
  of `decode()` is read into `$<name>Field`: `Version` of `LeaderChangeMessage` overwrote `$version`, the version
  passed to its structs. `tests/Generator/GeneratorTest.php` tests the generator, and `generatedCodeIsUpToDate()`
  fails on a stale or extra file. Commit the generator change and the generated files together.
- Kafka error codes are mapped through `Protocol\ErrorCode` and the enums of `Protocol\Error\`.
  A raw number is compared only with `0` (no error).
- Whatever a broker sends, a decoding failure is a `Thesis\Kafka\Exception` (`MalformedResponse`): any other
  exception would escape the reader and fail the client's group.

### Errors

- Every exception of the library extends `Thesis\Kafka\Exception`, one class per failure in `src/Exception/`,
  with public readonly context properties. A failure of the network extends `NetworkException`: only those
  move a request to the next broker and are retried.
- Use `InvalidConfiguration` for invalid input from the caller and `UnexpectedValue` for invalid broker
  data. Check that ListOffsets returned every requested partition before reading offsets from the map.
  An offset of -1 means no record matched a timestamp. Reject it for an earliest or latest offset reset.
  Keep `LogicException` for programming errors such as using a client before starting it.

## Decisions

- `Client` is an `Async\Service`: `new` does no I/O, `start($group)` loads the metadata in the calling task,
  `stop()` closes the producers and the consumers it created, then the connections.
- `Producer::produce()` returns once the record is in a batch, with an `Async\Awaitable<Produced>` per record:
  the `Deferred` that `ReadyBatch` completes, also the one `produceSync()` awaits. The user decided on it when
  `Deferred` became an `Awaitable`. A batch gets its result in a send, a linger timer or the caller of `close()`,
  where nothing may wait or throw: completing a `Deferred` does neither, and no user code runs in the producer.
  A failed `Deferred` that nobody awaits fails nothing. `flush()` and `close()` wait for the results only.
  Rejected: a callback with the result as a second parameter (`Produce(ctx, record, promise)` of franz-go),
  which was here before `Awaitable`: the callbacks needed a daemon per partition, `flush()` waited for them
  and deadlocked when one called `flush()`. Rejected: a task of the client's group per record
  (`$group->task()`): its unawaited or foreign-awaited failure cancels the group, and it costs a fiber per record.
  Rejected: a `Task` implemented over the `Deferred`: `cancel()` had no honest meaning, the record was sent anyway.
  Rejected: a blocking `produce()` with `produceBatch()`: a caller of a manual flush had to start a task per call
  and wait until the record was in a batch.
- A failed record is logged at the error level once, whoever awaits it: nobody may. The sender logs
  a failed send (`produce failed permanently`), `ReadyBatch::abort()` logs a batch given up by `close()`,
  and `queueList()` logs each record it cannot add to a batch. This also covers `produceSync()`, which
  throws only the first error in the list.
- `Protocol\Reader` and `Protocol\Writer` stay a codec of their own over a string instead of `Io\Buffer`:
  Kafka needs a rewind (`Reader::reset()`, an ApiVersions body decoded twice), compact and nullable forms
  with their own errors, and about 500 generated classes call them.
- The generator keeps `null` for a nullable field that a version does not have. The Java client gives `""`,
  an empty array or an empty struct there.
- `ramsey/uuid` stays for topic ids: the user decided to keep `UuidInterface` in the API.
- TLS is `Thesis\Net\ClientTls` in `Config::$tls`. The `Config\TLSConfig` of the older package is gone.
- The tests are integration tests against the brokers of `compose.yaml`: no mocks of the broker, the connection
  or the cluster. A test goes through the public API (`Client`, `Producer`, `Consumer`).
- `kafka-plain-standalone` serves TLS on 9094 and SASL PLAIN over TLS on 9095. At startup it generates a
  self-signed certificate for its advertised name. Only the public certificate reaches PHP through the
  read-only volume. Trust it with `ClientTls::$caFile` so the tests still check the broker name.
- The kit (`Testing\Setup::test()`) runs a scenario in a task of its own `async()` group. The clients, proxies
  and broken peers of the kit run their daemons in that group, and the cleanup runs in the body of the group
  after the scenario's task has ended. Trap: a task cancelled by the scenario's time limit cannot start
  the task of a `timeout()`, not even under `shield()`, so a cleanup in the scenario's own `finally` could not
  bound its steps.
- A client loads the metadata at its start and then talks to the brokers it names. So a proxy to the main cluster
  is only on the path of the start: a test that needs every connection behind a proxy runs on
  `Kafka::PROXIED_BROKER`, whose listener advertises the port of the proxy (`Kafka::proxiedClient()`).
  A client cannot start on a `BrokenPeer` at all: its tests send requests through `Kafka::cluster()`.
- What leaks after a step is checked with `Kafka::tasksLeftAfter()`, which observes the tasks the step starts
  (`Thesis\Async\observe()`). Rejected: asserting that a nested group of the step ends: a group cancels its
  daemons when its body returns, and the daemons of a client belong to the group of its `start()` anyway.
  An error that reached the event loop of the older package is now a failure of the run's group: the test fails.
- `Expect::exception()->fromMethod(Client::class, ...)` does not see a request's exception: the request runs
  in the task of its `RequestLimit`, and the trace of an exception is the stack of the fiber that created it.
- A scenario calls `produce()` itself when the next step (a flush, a close, a stall of the broker) needs
  the record in a batch: the call returns once it is. The awaitable it returns is awaited with a time limit
  through `Kafka::await()` and `Kafka::errorOf()`. Only a call that may wait before the hand-over
  (for a slow partition, for the metadata of a topic) runs in a task through `Testing\ProduceCall`,
  which tells whether the call has returned in time. A call that is expected to fail runs in `thrown()`
  inside its task: a failed task that nobody awaits cancels the scenario.
- `mutationTesting: false`: `make infect` does not start the brokers.
- Not carried over from the older repository: its journal of tasks (`docs/journal/`), its skills and its CI.
  The open tasks are in `ideas/kafka.md`.
