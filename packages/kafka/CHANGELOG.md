# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

The package moved from [thesis-php/kafka](https://github.com/thesis-php/kafka), which ran on amphp,
to the [Thesis monorepo](https://github.com/thesis-php/thesis) and is rewritten
on [thesis/async](https://github.com/thesis-php/async) and [thesis/net](https://github.com/thesis-php/net).
The API of the branch `0.1.x` is gone, see `README.md`.

### Added

- The package includes runnable examples in `examples/`.

- Transactional producers with `transactional()` and `beginTransaction()`. A transaction can include
  group offsets with `sendOffsets()`. `TransactSession::process()` runs until closed, commits each
  batch separately and retries after a rebalance. Direct and group consumers filter aborted
  records at `ReadCommitted`.
  Transactional producers and transactions reject cloning and serialization.
- `Client`, a service of thesis/async: `start($group)` loads the cluster metadata, `stop()` closes its producers,
  consumers and connections, including handshakes in progress. `Client::request()` sends requests to broker
  listeners and retries administrative requests once after `NotController`.
- `Producer` with batches per partition, linger, retries, compression and an idempotent mode:
  `produce()` returns an `Awaitable` of the result of each record, `produceSync()` waits for the results,
  `flush()`, `close()`.
  Ready partitions share a request per broker. Retries reuse the encoded batch, including custom compression.
- Gzip, Snappy, LZ4 and Zstd batches with an optional `Consumer\Config::$maxDecompressedBytes` limit.
  Custom codecs receive the limit as the second argument of `Compressor::decompress()`.
- Idempotent producers wrap partition sequences at the 32-bit limit and obtain a new producer ID
  when they exhaust the epoch.
- `Consumer` of all partitions of a topic or as a member of a consumer group, with rebalancing, commits,
  autocommit, `ConsumeMode::Poll` and the callback form `Client::consume()`.
  `commitRecords()` rejects records this consumer delivered before losing their partition, even if it
  has since regained that partition.
- `Client::createPartitionConsumer()` with per-partition starting offsets, `ConsumerSession::seek()`
  and `offsetForTime()` for timestamp lookups.
- An oversized batch pauses its partition. Resume with `seek()` at `Exception\DecompressedSizeExceeded::$nextOffset`.
- Static membership with `Consumer\GroupConfig::$groupInstanceId` and automatic rebalancing when a topic
  gains partitions, disappears or returns. Balancers receive `Consumer\GroupMember::$groupInstanceId`.
- Group consumers retry temporary coordinator failures. Fetches rotate partitions and restart at a rebalance.
- `Consumer\Record::$timestampType` identifies whether the producer (`CreateTime`) or the broker
  (`LogAppendTime`) set the timestamp.
- TLS through `Thesis\Net\ClientTls`, SASL PLAIN and SCRAM with re-authentication.
- A configurable client ID on every request, per-connection throttling for broker quotas (KIP-219)
  and `Protocol\Errors::for()` to collect broker errors.
- `Exception\InvalidConfiguration` for invalid seed addresses, missing producer topics and Kafka
  `STRING` fields over 32,767 bytes. Incomplete `ListOffsets` replies raise `Exception\UnexpectedValue`.
