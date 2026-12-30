# Producer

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

## Idempotent producer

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

## Transactions

- Keep writes on a single-use transaction handle. An old handle must never enqueue into a later
  transaction. Keep its producer alive until the transaction ends. The client tracks owners by weak
  reference, so a temporary producer would otherwise escape shutdown. Serialize admission with
  the final flush. A dropped delivery result can veto commit.
- The first handshake pins the finalized `transaction.version` for the cluster. Supported API versions
  alone can select KIP-890 too early during an upgrade. Before level 2 register partitions and offsets
  explicitly and keep sequences across transactions. At level 2 use the identity returned by EndTxn.
  After a sequence gap only the coordinator may raise the epoch. Pass the old ID and epoch to InitProducerId
  so recovery cannot fence a replacement.
- Never abort after an ambiguous commit. Retire the producer. Abort a failed callback in a daemon of
  the client's group so cancellation cannot prevent the coordinator request.
- To test fencing on send, write to a partition the old producer has yet to register. On Kafka 3.9
  an already registered partition can return `InvalidTxnState` after the replacement commits.
  That error is fatal but does not identify a new owner.
- Transactional offsets require records delivered in this generation, even for retained partitions.
  Send TxnOffsetCommit to the group coordinator. Confirm membership with a heartbeat after draining
  output and recheck the live session before EndTxn.
  On abort seek only within the original generation. A new generation fetches stable offsets because
  the markers of a previous transaction may still be in flight.
- Retry a rebalance inside `TransactSession::process()` only after the handler has returned.
  An exception from the handler can describe another transaction. Propagate it to the caller.
- A session close during a batch waits to release the group membership until the transaction ends.
  Return to the handler immediately so it can finish. Between batches close the consumer to wake the reader.
- For each Fetch partition sort aborted starts, then skip that producer through its abort marker.
  Check CRC and advance the cursor even for a skipped batch. A producer can commit again in the same fetch.

## Delivery decisions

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
