# Kafka roadmap

[Fixes](#fixes) · [Before release](#before-release) ·
[Deferred work](#deferred-work) · [Audit notes](#audit-notes)

[`thesis/kafka`](../packages/kafka/README.md) moved from amphp to thesis/async in the
[monorepo](../agents/imports.md). Task numbers come from the old repository's `0.1.x` journal.
They identify tasks across the move.

## Fixes

| Task | What to check |
| --- | --- |
| [037 Mutation testing](#037-mutation-testing-on-clean-brokers) | Timed-out mutants leave topics behind and distort the mutation score. |

## Before release

- **036 Release preparation.** No details in the journal.

## Deferred work

These were not part of `0.1.x`. They have no active task numbers.

- Share groups (KIP-932). Needs a broker that supports them. The generator fix for the null marker of a nullable
  struct is done.
- The new consumer group protocol (KIP-848).
- Cooperative rebalancing (KIP-429). The join sends the balancer metadata, but the consumer still
  revokes the whole assignment at every rebalance.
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
- Two-phase commit (KIP-939).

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

## Audit notes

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
