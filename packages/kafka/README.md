<!-- #region title -->
# Thesis Kafka
<!-- #endregion title -->

<!-- #region description -->
Kafka client in pure PHP: batching, transactions, group and direct consumers, SASL and TLS.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/kafka/php)](https://packagist.org/packages/thesis/kafka)
[![Release](https://img.shields.io/github/v/release/thesis-php/kafka)](https://github.com/thesis-php/kafka/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/kafka/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=kafka)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/kafka/src)
<!-- #endregion badges -->

<!-- #region repository -->
> This read-only repository mirrors
> [`packages/kafka`](https://github.com/thesis-php/thesis/tree/main/packages/kafka).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

This client speaks the Apache Kafka wire protocol in pure PHP, without librdkafka or an extension.
It runs on [thesis/async](https://github.com/thesis-php/async): a producer batches records per partition,
a consumer reads a topic directly or as a member of a consumer group, and the task tree cancels every wait.

> **Experimental.** The API is unstable.

## Installation

```shell
composer require thesis/kafka
```

Requires 64-bit PHP 8.6+.

## Quick start

A `Client` does no I/O until `start()`. It runs its background work in the group you give it: the readers
of the connections, the senders of a producer, the fetch loops and the heartbeats of a consumer.

```php
use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Producer;
use function Thesis\Async\async;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

$client = new Client(new Config(seeds: ['kafka-1:9092', 'kafka-2:9092', 'kafka-3:9092']));

async(static function (Group $group) use ($client) {
    $client->start($group);

    try {
        $producer = $client->createProducer(new Producer\Config(defaultTopic: 'events'));
        $producer->produceSync(new Producer\Record('hello'));
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
```

The broker sees `Config::$clientId` (default `thesis`) on every request, including the initial handshake.

`start()` connects to the first seed broker that answers and loads the metadata of the cluster,
so a wrong address or a failed authentication is thrown there. `stop()` closes the producers and the consumers
that the client created, then the connections. A stopped client does not start again: create a new one.
Stop the client while its group is alive. When the group is already cancelled, `timeout()` throws `Cancelled`
at once, the consumers leave their groups without a last commit, and the group closes the connections.

No call takes a timeout or a cancellation. Every wait belongs to the calling task: `timeout()` bounds it,
and a cancelled group stops it. The examples below skip the bootstrap.
The [examples](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples) directory has runnable files.

## Producer

Create a producer from the client. `defaultTopic` is used when a record has no topic of its own.
If both are missing, `produce()` throws `Exception\InvalidConfiguration` for a single record.
For a list, the affected record's `await()` throws it.

```php
use Thesis\Kafka\Producer;

$producer = $client->createProducer(new Producer\Config(defaultTopic: 'events'));
```

### Produce

`produce()` puts the record into the batch of its partition and returns. It does not wait for the broker.
The producer sends the record by its rules (the linger time, a full batch, `flush()`, `close()`).
The call returns an `Awaitable` of thesis/async for the result of the record.

The first open batch starts the producer's `linger` interval (5 ms by default). Batches opened later
in the interval share its deadline. A full batch can leave earlier. Setting `linger` to zero disables
the timer. In manual mode only `flush()` and `close()` release batches.

Ready batches for different partitions on the same broker share a Produce request, even across topics.
The producer splits large requests and sends another request for a second batch of the same partition.
Each partition keeps its own queue and limit on outstanding batches.

```php
use Thesis\Kafka\Producer;

$result = $producer->produce(new Producer\Record('hello'));

// Other work, more records.

$produced = $result->await();

echo "Delivered to partition {$produced->partition} at offset {$produced->offset}\n";
```

`await()` waits until the record has a result. It returns `Producer\Produced` when the broker has acknowledged
the record, and throws when the record has failed. The error is the error of the delivery, or
`Exception\ProducerClosed` when a `close()` with a time limit gave up the record. You can call `await()`
many times and in any task. It does not flush.

The record is sent whether or not anyone awaits it. To bound the wait for one record, call `await()` inside
`timeout()`: when the limit ends, only the wait stops, and the record is still sent.

```php
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

$produced = timeout(sec(5), $result->await(...));
```

You may drop the awaitable. A failed record is logged at the error level with its topic and partition.

Pass a list to hand over many records. The call returns an awaitable per record, in the order of the list.
Each record has its own result: some may be acknowledged while others fail.

```php
$results = $producer->produce([
    new Producer\Record(value: 'a', topic: 'events'),
    new Producer\Record(value: 'b', topic: 'events'),
]);

foreach ($results as $result) {
    $produced = $result->await();
}
```

A record of a list that cannot be put into a batch, for example because its batch is full in manual-flush
mode, gets this error as its result, and the call goes on with the next records. For a single record,
`produce()` throws this error.

Before the record is in a batch, `produce()` can wait for the metadata of the topic, the producer id
or a slow partition. When the caller is cancelled during these waits, the record is not sent.
Once `produce()` has returned, the record is sent.

### Sync produce

`produceSync()` sends the records and waits until each one has a result. Other tasks run while it waits.
It does not flush: the linger time and manual-flush mode apply as usual. Pass one record or a list.
It returns `Producer\Produced` for one record and a list of them, in the order of the input, for a list.
For a list, the producer logs each record it cannot add to a batch at the error level.
`produceSync()` throws the first error in input order.

```php
$produced = $producer->produceSync([
    new Producer\Record(value: 'a', topic: 'events'),
    new Producer\Record(value: 'b', topic: 'events'),
]);
```

To bound the wait, call it inside `timeout()`. When the limit ends, the records that are already in batches
are still sent. To get the result of each record anyway, use `produce()`.

```php
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

timeout(sec(5), static fn() => $producer->produceSync(new Producer\Record('hello')));
```

### Idempotent producer

Set `enableIdempotence: true`. The broker then drops duplicates, so a retry does not write the same record twice.

```php
$config = new Producer\Config(defaultTopic: 'events', enableIdempotence: true);
$producer = $client->createProducer($config);
```

A record can still fail, for example when the broker rejects it or when all attempts run out of time.
Only this record and the records of its batch fail. The producer then raises its epoch,
and the partition starts its sequence at 0 again, so the next records of the partition are delivered
in the order of `produce()`. After epoch 32767 the producer obtains a new ID and resets the sequences
of all partitions. Sequence numbers wrap from 2147483647 to 0.
After a timeout the producer does not know whether the broker wrote the failed record:
it may be in the topic once.

### Manual flush

With `flushManually: true` the producer does not send batches on its own. You call `flush()` when you want them
sent. Use it to group many records into few requests.

```php
$config = new Producer\Config(defaultTopic: 'events', flushManually: true);
$producer = $client->createProducer($config);

for ($i = 0; $i < 100; ++$i) {
    $results[] = $producer->produce(new Producer\Record("record={$i}"));
}

$producer->flush();
```

`flush()` returns once every record has a result, so an `await()` after it does not wait. `flush()` does not
throw the errors of the records: they are in the awaitables and in the log. When a batch is full, `produce()` throws `Exception\BatchFull`:
call `flush()` and produce the record again.

See [examples/produce-manual-flush.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/produce-manual-flush.php).

### Timeouts and retries

Each attempt to send a batch has a time limit: `produceTimeout` of the producer plus `requestTimeout`
of the client. The broker can use the whole `produceTimeout` to wait for the replicas.
The rest is for the network.

When a broker does not answer in this time, the attempt fails like a lost connection. A connection that was
silent for the whole time is closed, and the next attempt uses a new one. The producer makes at most
`produceAttempts` attempts. When the last one gets no answer, the records fail with `Exception\ProduceTimedOut`.
The producer compresses each batch once and reuses the same bytes on every retry.
When the broker acknowledges some partitions and reports errors for others, only the partitions with
retriable errors are sent again. If the whole request times out, every batch in it can be retried.

Without `enableIdempotence: true`, a retry can write the batch twice: the broker can get the first attempt
while only the answer is lost.

```php
use Thesis\Kafka\Exception\ProduceTimedOut;
use function Thesis\Time\sec;

$producer = $client->createProducer(new Producer\Config(
    defaultTopic: 'events',
    produceTimeout: sec(10),
    produceAttempts: 3,
));

try {
    $producer->produceSync(new Producer\Record('hello'));
} catch (ProduceTimedOut $exception) {
    echo "No answer for {$exception->topic}-{$exception->partition}\n";
}
```

See [examples/produce-timeout.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/produce-timeout.php).

A slow partition makes only the callers of this partition wait. When a `produce()` fills a batch,
the next calls for this partition wait until the partition takes this batch to send it.
The calls for other partitions and topics do not wait.

### Close

`close()` sends the open batches at once, without the linger time. Then it waits until every record has
a result, and closes the connections. After the call, `produce()` and `produceSync()` throw
`Exception\ProducerClosed`.

```php
$producer->close();
```

Each attempt has a time limit, but with retries this wait can be long. Bound it with `timeout()`.
When the limit ends, the records that are not delivered yet fail with `Exception\ProducerClosed`,
the producer is closed anyway, and `timeout()` throws `TimedOut`.

```php
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

timeout(sec(5), $producer->close(...));
```

Use `flush()` to wait for the records and keep the producer open.
See [examples/produce-close.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/produce-close.php).

## Transactions

Give each running producer a unique transactional ID. Reuse it when restarting the same worker.
The first transaction obtains a producer ID and epoch from Kafka and fences the previous owner.
The default transaction timeout is 60 seconds. Pass a duration as `transactionTimeout` to change it.
Transactions always use idempotent writes and require `Acks::All` and `maxInflightProduceRequest: 1`.

```php
use Thesis\Kafka\Producer;
use Thesis\Kafka\Transaction;

$producer = $client->createTransactionalProducer('orders-1', new Producer\Config('orders'));

$orderId = $producer->transactional(static function (Transaction $tx): string {
    $tx->produce(new Producer\Record('paid', key: 'order-42'));
    $tx->produce(new Producer\Record('issue receipt', key: 'order-42', topic: 'jobs'));

    return 'order-42';
});
```

`transactional()` returns the callback result after commit. If the callback throws or its task is
cancelled, the producer aborts and propagates the original error. Only the producer can end a callback's
transaction. The callback runs once. Kafka cannot roll back an HTTP request or a database write.

See [examples/transaction-closure.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/transaction-closure.php).

For manual control, keep the transaction until you commit or abort it.

```php
$tx = $producer->beginTransaction();

try {
    $tx->produce(new Producer\Record('paid', key: 'order-43'));
    $tx->commit();
} catch (\Thesis\Kafka\Exception\AbortableTransaction $error) {
    $tx->abort();
    throw $error;
} finally {
    $producer->close();
}
```

Only one transaction can be open at a time. Reusing an ended handle throws `Exception\InvalidTransactionState`.
Cloning, serializing or unserializing a transactional producer or transaction throws `BadMethodCallException`.
`flush()` sends buffered records. `produceSync()` flushes even in manual mode. An acknowledgement
stays valid after abort. It means the broker received the record. Committed readers see it only after
commit. Both commit and abort drain the batches first, including records whose awaitables were dropped.
Closing a producer aborts an open transaction.

See [examples/transaction-manual.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/transaction-manual.php).

The client retries coordinator changes and temporary delivery failures within the configured limits.
The transaction exceptions carry `$transactionalId` and `$errorCode` (null without a Kafka error code).

- After `Exception\AbortableTransaction`, abort a manual transaction before starting another.
  The callback form does this for you.
- After `Exception\FatalTransaction`, close the producer. If the answer to commit was lost, the
  transaction may already have committed. Check the outcome before replaying work.
- `Exception\ProducerFenced` is a fatal error. Stop the old worker. Starting another producer with
  its ID would fence the replacement.

### Commit consumer offsets with output

Use the original records from one group consumer with autocommit off. For each partition,
`sendOffsets()` uses the highest offset supplied across calls plus one. The consumer must still
belong to the same generation. Wait for the transaction to finish before making ordinary commits.

```php
foreach ($consumer->consume() as $batch) {
    $producer->transactional(static function (Transaction $tx) use ($consumer, $batch): void {
        foreach ($batch as $record) {
            $tx->produce(new Producer\Record($record->value, key: $record->key));
        }
        $tx->sendOffsets($consumer, $batch);
    });
}
```

After an abort, the consumer's local position stays where it was. Retry the batch or seek before
reading more. For automatic replay use a session.

### Process a stream of batches

`createTransactSession()` owns a group consumer and a transactional producer. It requires
`ReadCommitted` and autocommit off. Call `process()` once. It runs in the calling task until the
session closes, the task is cancelled or an error escapes. Each batch gets its own transaction
for output and input offsets. If a rebalance prevents the commit, the session aborts and waits for
the next batch from its current assignment within the same call. Another member may now own the
original partition. If this member has no records to process, the call waits for new input.

```php
use Thesis\Kafka\Consumer;

$session = $client->createTransactSession(
    topics: 'orders',
    transactionalId: 'receipts-1',
    consumer: new Consumer\Config(
        isolationLevel: Consumer\IsolationLevel::ReadCommitted,
        group: new Consumer\GroupConfig('receipts'),
    ),
    producer: new Producer\Config('receipts'),
);

try {
    $session->process(static function (array $batch, Transaction $tx): void {
        foreach ($batch as $record) {
            $tx->produce(new Producer\Record('received', key: $record->key));
        }
    });
} finally {
    $session->close();
}
```

Call `$session->close()` from the handler or another task to stop. If a batch is in progress,
`close()` returns immediately and the loop shuts down after the transaction ends. Otherwise it
wakes the waiting reader and closes the session.

If the handler throws, the session aborts and rethrows. On an open session the next call reads the batch again
if this member still owns it. After a rebalance each member resumes from stable committed offsets.
Exactly-once processing covers the Kafka records and offsets. The handler itself may run again.

The [consume-transform-produce example](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/consume-transform-produce.php)
reads an item from `order-items`, multiplies its quantity by its unit price and writes the total
to `order-totals` under the same key. A second consumer reads the committed result.

## Compression

A producer sends uncompressed batches by default. Choose a compressor for all batches of a producer.
A consumer reads the codec from each batch and uses the installed extensions automatically.

```php
use Thesis\Kafka\Compressor\Zstd;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Producer;

$producer = $client->createProducer(new Producer\Config(compressor: new Zstd()));
$consumer = $client->createConsumer('events', new Consumer\Config(maxDecompressedBytes: 8 << 20));
```

| Compressor | PHP extension | Format |
| --- | --- | --- |
| `Compressor\Gzip` | `zlib` | Gzip |
| `Compressor\Snappy` | `snappy` | Writes a raw block and reads both raw blocks and Java's xerial streams |
| `Compressor\Lz4` | `lz4` with `lz4_compress_frame` and `lz4_uncompress_frame` | LZ4 frames |
| `Compressor\Zstd` | `zstd` | Zstandard frames, including streams without a content size |

Each extension is optional. If the consumer lacks a codec, it throws `Exception\UnsupportedCodec`.
A decompression limit with Zstd requires `zstd_uncompress_init` and `zstd_uncompress_add`.

To run [the compression example](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/compression.php)
from the monorepo, create the topic once in the local test cluster.

```shell
make up
docker compose exec kafka-1 /opt/kafka/bin/kafka-topics.sh --bootstrap-server localhost:9092 \
    --create --topic events --if-not-exists
make run CMD="php packages/kafka/examples/compression.php"
```

`maxDecompressedBytes` limits the encoded records of one batch after decompression, including record
headers and framing. It also applies to uncompressed batches. The default is `null` (no limit).
A batch exactly at the limit passes. A larger batch pauses its partition and ends the current iteration with
`Exception\DecompressedSizeExceeded`. The exception carries the `codec`, the `limit` in bytes and the
[offsets for resuming](#skipping-an-oversized-batch).

This limit does not bound peak memory. Snappy checks the size before decoding each block.
Gzip and Zstd check as they decompress. LZ4 checks the frame's content size when present.
Without it, the extension decompresses the whole frame before the client can check the size.

## Consumer

By default, `Consumer\IsolationLevel::ReadUncommitted` includes records of open and aborted transactions.
With `isolationLevel: Consumer\IsolationLevel::ReadCommitted`, direct and group consumers read up to
the last stable offset and skip aborted batches. Both modes skip control records, so offsets can have gaps.

`Consumer\Record::$timestamp` is a Unix timestamp in milliseconds. Check `$record->timestampType` to see
who set it. With `Consumer\TimestampType::CreateTime`, each record keeps the producer's timestamp.
With `Consumer\TimestampType::LogAppendTime`, all records in a batch share the time the broker appended it.

### Manual consume

Without a group, `createConsumer()` reads every partition of the topic. Iterate the batches it yields.
A batch is a non-empty list of records of one partition, in offset order.

```php
$consumer = $client->createConsumer(['events']);

foreach ($consumer->consume() as $batch) {
    // handle $batch
}
```

See [examples/consume-manual.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/consume-manual.php).

### Manual partition assignment

Use `createPartitionConsumer()` to read a fixed set of partitions. Each partition can start at its own offset.
For example, read partition 0 from its earliest available record and partition 2 from offset 1500.

```php
use Thesis\Kafka\Consumer\Partition;

$consumer = $client->createPartitionConsumer([
    new Partition('orders', 0),
    new Partition('orders', 2, offset: 1500),
]);
```

Pass a `Consumer\Config` as the second argument to set `autoOffsetReset` for partitions without a starting
offset and for positions outside the log. Manual assignments have no rebalances or commits. A duplicate
partition or a config with a group throws `Exception\InvalidConfiguration`. The first `consume()` checks
the assignment against broker metadata and throws `Exception\UnknownPartition` for a missing partition.

### Group consumer

Pass a `GroupConfig` to join a consumer group. The members of the group share the partitions,
and the group rebalances them when members come and go. The leader also starts a rebalance when
a subscribed topic gains partitions, disappears or comes back. It checks the latest metadata after
each heartbeat. The client refreshes metadata every `metadataMaxAge` (5 minutes by default).
The next generation starts fetching without waiting for the old fetch to reach `maxWait`.

```php
use Thesis\Kafka\Consumer;

$consumer = $client->createConsumer(['events'], new Consumer\Config(
    group: new Consumer\GroupConfig(groupId: 'thesis-consumer'),
));

foreach ($consumer->consume() as $batch) {
    // handle $batch
    $consumer->commitRecords($batch);
}
```

See [examples/consume-group.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/consume-group.php).

For a static member, set `groupInstanceId` in `GroupConfig` to a name unique within the group.
Reuse the name when the worker restarts. On close the coordinator keeps its slot until `sessionTimeout`
expires. If another worker takes the name, the coordinator fences the old worker. Its next heartbeat
fails and `consume()` throws `Exception\ProtocolError` with `ErrorCode::FencedInstanceID`.
Range and round-robin assign partitions to static members in instance ID order, then to dynamic members
in member ID order. Custom balancers receive the instance ID in `Consumer\GroupMember::$groupInstanceId`.

### Start position

`autoOffsetReset` tells the consumer where to read when it has no position. This happens in two cases:

- a group has no committed offset for a partition, or a consumer has no group;
- the position is out of the range of the log, for example after the retention of the topic
  has deleted the records at the position.

| Value | What the consumer does |
|-------|------------------------|
| `AutoOffsetReset::Earliest` (default) | Reads from the first record in the log. |
| `AutoOffsetReset::Latest` | Reads only the records that come after the reset. |
| `AutoOffsetReset::None` | Does not choose. A group consumer without a committed offset throws `Exception\NoOffsetForPartitions`. A position out of range throws `Exception\OffsetOutOfRange`. |

Without a group, `None` requires `createPartitionConsumer()` with an explicit offset for every partition.
Otherwise the factory throws `Exception\InvalidConfiguration`.

```php
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception\OffsetOutOfRange;

$consumer = $client->createConsumer(['events'], new Consumer\Config(
    autoOffsetReset: Consumer\AutoOffsetReset::None,
    group: new Consumer\GroupConfig(groupId: 'thesis-consumer'),
));

try {
    foreach ($consumer->consume() as $batch) {
        // handle $batch
    }
} catch (OffsetOutOfRange $exception) {
    echo "No records at offset {$exception->offset} of {$exception->partition}\n";
}
```

### Seeking by offset or time

`offsetForTime()` returns the first offset at or after a `DateTimeImmutable`, or `null` if no record matches.
It leaves the position unchanged. Kafka stores whole milliseconds, so the lookup rounds a fractional
millisecond up. Times before the Unix epoch throw `Exception\InvalidConfiguration`.

```php
use Thesis\Kafka\TopicPartition;

$partition = new TopicPartition('orders', 0);
$offset = $consumer->offsetForTime($partition, new DateTimeImmutable('-1 hour'));

if ($offset !== null) {
    $consumer->seek($partition, $offset);
}
```

`seek()` moves forward or backward and discards prefetched batches of that partition. Other partitions
keep their positions. To skip a record you have received, seek to `$record->offset + 1` on `$record->toTopicPartition()`
and leave the current batch. The next delivery can start in the middle of that batch.

Without a group you can seek before the first `consume()`. A group member can seek only while it owns
the partition and fetching has started. Seeking outside the assignment throws `Exception\UnknownPartition`.
Both methods are also available on the `ConsumerSession` passed to a callback.

A seek leaves committed offsets unchanged. It clears the partition's pending progress for `commitUncommitted()`
and autocommit. A commit already in flight can still finish. After a rebalance the group resumes from its
committed offsets.

### Skipping an oversized batch

A pull consumer reports an oversized batch after delivering earlier batches from that partition. The next
`consume()` can read other partitions. To resume the paused partition, seek to a new position. Skipping
to `nextOffset` discards every record in the batch. A later commit past it also covers those records.

```php
use Thesis\Kafka\Exception\DecompressedSizeExceeded;

while (true) {
    try {
        foreach ($consumer->consume() as $batch) {
            // Handle the records.
        }

        break;
    } catch (DecompressedSizeExceeded $error) {
        if ($error->partition === null || $error->nextOffset === null) {
            throw $error;
        }

        echo "Skipping batch at {$error->partition} offset {$error->firstOffset}\n";
        $consumer->seek($error->partition, $error->nextOffset);
    }
}
```

The callback loop ends on this error and `await()` throws it. Use the pull API to recover in place.
A corrupt checksum is fatal because the consumer cannot trust the batch boundaries.
See [examples/consume-partition.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/consume-partition.php).

### Poll loop

`ConsumeMode::Poll` waits for the first batch for at most `pollTimeout` of the consumer config.
Then it also returns the batches that are in the buffer of the consumer at this moment, without a wait,
and ends. When the time ends before the first batch, it returns nothing.
Use it to do other work between polls.

`prefetchBufferSize` of the consumer config limits the buffer. When the buffer is full, the fetch waits
for the reader.

```php
use Thesis\Kafka\Consumer;

while (true) {
    foreach ($consumer->consume(Consumer\ConsumeMode::Poll) as $batch) {
        // handle $batch
    }
}
```

### Close and errors

Only one `consume()` reads at a time. A second call throws `Exception\ConsumerBusy`. The iterable
of `consume()` holds the consumer until its iteration ends or the iterable is destroyed.

When the task that iterates is cancelled, for example by `timeout()`, the iteration ends with that
cancellation and the consumer stays open. The batches in the buffer stay for the next `consume()`,
so no record is lost.

`close()` stops the fetch and closes the connections. A dynamic member leaves its group.
A running `consume()` gives no other batch and ends without an exception. Buffered batches are dropped.
You can call `close()` many times, even before the first `consume()`. A closed consumer throws
`Exception\ConsumerClosed` from every `consume()`.

The group retries temporary coordinator failures with a backoff, including failures during discovery.
Each heartbeat and offset fetch has `sessionTimeout` (45 seconds by default) for all attempts.
Join and sync each get an extra `rebalanceTimeout` for the coordinator to wait for other members.
A commit request has `requestTimeout`. If retries run out of time, the request fails with
`Exception\RequestTimedOut`.

A fatal error closes the consumer at once. The fetch and autocommit stop, a dynamic member leaves
the group and the connections close. Fatal errors include an unrecoverable [fetch error](#fetch-errors)
and a failed join, sync, heartbeat or offset lookup. The waiting `consume()` throws the error.
When no `consume()` waits, the next one throws it. After that `consume()` throws `Exception\ConsumerClosed`.
An exception of your own code inside the `foreach` does not close the consumer.

A failed start of a consumer without a group is not fatal, for example when the broker is not reachable.
If a setup request times out, `consume()` throws `Exception\RequestTimedOut`.
The next `consume()` tries to start again.

```php
use Thesis\Kafka\Exception;
use Thesis\Kafka\Exception\ConsumerClosed;

try {
    foreach ($consumer->consume() as $batch) {
        // handle $batch
    }
} catch (ConsumerClosed) {
    // the consumer was closed before
} catch (Exception $exception) {
    // a fatal error: the consumer is closed now
}
```

### Commit

There are two ways to commit in a group.

`commitRecords()` commits the records you pass. For each partition it commits the highest offset + 1.
A committed offset covers every record before it, so commit only when the whole prefix is processed.

```php
$consumer->commitRecords($batch);
```

`commitUncommitted()` commits the delivered position of each partition that the member owns now.
This is the position behind the last batch that the consumer gave you, also the batch you work on now.
You do not pass the records back. Already committed offsets are skipped, so it does nothing when no new
batch arrived, and also before the first join.

```php
$consumer->commitUncommitted();
```

Both methods throw when the commit fails. A failed commit does not close the consumer, and the positions stay,
so a later commit can send them.

- `Exception\CommitRejected` means the member does not own the partitions in `$partitions`, lost them
  since delivery, or the broker rejected the commit during a rebalance. Nothing is committed.
  If a partition returns to you, read it again from the group's committed position. Another member
  may have advanced it. Passing even one record this consumer delivered before losing that partition
  rejects the whole call locally. This check uses the original record objects. Records from partitions
  you kept through a rebalance remain valid. When the broker rejects a commit, the previous exception
  is the broker's `Exception\ProtocolError`.
- `Exception\RequestTimedOut`: the coordinator did not answer in time.
- `Exception\ConsumerClosed`: the consumer is closed, or a fatal error has closed it.
- Any other error of the broker is `Exception\ProtocolError`.

```php
use Thesis\Kafka\Exception\CommitRejected;

try {
    $consumer->commitRecords($batch);
} catch (CommitRejected $exception) {
    // Discard the stale batch. Resume from the group's committed position.
}
```

See [examples/commit-uncommitted.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/commit-uncommitted.php).

### Autocommit

Set `autocommit: true` to commit the processed position on a timer. Set the period with `autocommitInterval`.
The next interval starts when the previous periodic commit finishes.

A batch is processed when the `foreach` over `consume()` asks for the next batch, or when the iteration ends
on its own after this batch: the end of a `Poll` or `close()`. A batch whose loop body ends with `break`,
with an exception or with a cancellation is not processed. A batch whose generation ends at a rebalance
while you work on it is not processed either: its partition can belong to another member now.
A later processed batch of the same partition covers such a batch.

Autocommit never commits the batch you work on. The consumer also commits the processed position before
it rejoins the group at a rebalance, and at `close()`. `close()` does not wait for the batch in work:
this batch is not committed, and the next member reads it again. The commit at `close()` has the request
timeout, but not more than the session timeout. A failure of these commits is written to the log.
It does not reach you and does not close the consumer.

```php
use Thesis\Kafka\Consumer;
use function Thesis\Time\sec;

$consumer = $client->createConsumer(['events'], new Consumer\Config(
    group: new Consumer\GroupConfig(
        groupId: 'thesis-consumer',
        autocommit: true,
        autocommitInterval: sec(5),
    ),
));
```

### Callback API

`Client::consume()` runs a callback for each batch in a background task of the client's group.
It returns a subscription that you close and await on shutdown. The loop runs until it is closed or fails,
also when you do not keep the subscription. The callback can close it too: the loop then gives it
no other batch.

```php
use Thesis\Kafka\Consumer;
use Thesis\Kafka\ConsumerSession;
use function Thesis\Async\awaitShutdownSignal;

$subscription = $client->consume(
    ['events'],
    static function (array $records, ConsumerSession $session) {
        // handle $records
        $session->commitRecords($records);
    },
    new Consumer\Config(group: new Consumer\GroupConfig(groupId: 'thesis-consumer')),
);

awaitShutdownSignal();
$subscription->close();
$subscription->await();
```

`await()` throws the error that ended the loop: a fatal error of the consumer or an exception of the callback.

See [examples/consume-group-callable.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/consume-group-callable.php).

### Fetch errors

The consumer handles fetch errors as follows.

- **Decompression limit exceeded.** The affected partition pauses until a seek or reassignment.
  See [Skipping an oversized batch](#skipping-an-oversized-batch).
- **Offset out of range.** The consumer resets the position by `autoOffsetReset`
  (see [Start position](#start-position)) and reads on. With `None` it stops.
- **An error that a new attempt can fix.** For example, the leader of a partition has moved, or a broker
  is down or does not answer. The consumer waits a little, asks for new metadata and tries again, without
  a limit of attempts. The pause grows up to 1 s. A partition goes on from its position at its new leader,
  so no record is lost or read twice. The other partitions do not wait for it.
  To stop the wait, cancel the task that iterates `consume()` or close the consumer.
- **Any other error.** For example, a partition error that no retry can fix, or a batch that the consumer
  cannot decode (`Exception\UnsupportedCodec`, `Exception\CorruptRecordBatch`). The consumer stops reading
  all partitions, `consume()` throws the error, and the consumer is closed
  (see [Close and errors](#close-and-errors)). A partition error comes as `Exception\ProtocolError`.
  A dynamic member leaves the group. With `Client::consume()`, `await()` throws the error.

The consumer rotates the first partition in requests to each broker so that a busy partition cannot
use up `maxBytes` on every fetch.

Each fetch has a time limit: `maxWait` of the consumer plus `requestTimeout` of the client. A connection
that was silent for this whole time is closed, and the next attempt uses a new one.

## Connection

`Config` takes the seed brokers as `host:port`. The client learns the other brokers from the metadata.
An address without a host or a valid port throws `Exception\InvalidConfiguration`.
When a broker changes its host or port, the client replaces its connection on the next metadata refresh.

```php
use Thesis\Kafka\Config;
use Thesis\Kafka\SASL;
use Thesis\Net\ClientTls;
use function Thesis\Time\sec;

$config = new Config(
    seeds: ['kafka-1:9093'],
    connectTimeout: sec(5),
    requestTimeout: sec(30),
    tls: new ClientTls(caFile: '/etc/ssl/kafka-ca.pem'),
    sasl: new Config\SASLConfig([new SASL\Authenticator\ScramSha512('user', 'secret')]),
);
```

TLS is a [`Thesis\Net\ClientTls`](https://github.com/thesis-php/net#tls). SASL supports PLAIN,
SCRAM-SHA-256 and SCRAM-SHA-512, and the client authenticates again before a session of the broker
expires (KIP-368).

When a broker reports a quota violation, the client waits for the requested `throttleTimeMs` before sending
more requests on that connection (KIP-219). Other connections can still send requests. The wait counts
towards the request timeout. Cancelling a request during this wait leaves the connection open.
With older protocol versions the broker already delayed the response, so the client skips the wait.

`requestTimeout` bounds a `Client::request()` call with its retries. A request that gets no answer in this time throws
`Exception\RequestTimedOut`. `Client::request()` sends requests from `Thesis\Kafka\Protocol\Generated`
to broker listeners. A request that requires a controller listener throws `Exception\NoCompatibleRequestVersion`.
If a broker answers `NotController` for a request supported by both listeners, the client refreshes metadata
and tries the listed controller once. If no broker is listed as controller or the retry gets `NotController`,
the client throws `Exception\NoAvailableController`. Other broker errors stay in the response.
Use `Thesis\Kafka\Protocol\Errors::for($response)` to collect errors from the response and its nested results.
When a Fetch response identifies topics by ID, partition errors use that ID in place of the topic name.

## Logging

`Client` accepts any PSR-3 logger as its second argument.

```php
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;

$client = new Client(new Config(seeds: ['kafka-1:9092']), $logger);
```

See [examples/consume-group.php](https://github.com/thesis-php/thesis/tree/main/packages/kafka/examples/consume-group.php).
