# Roadmap

## Phases

1. Build the [uptime monitor](uptime-monitor.md) with in-memory history and streamed updates.
2. Implement [Postgres](postgres.md) with a connection pool, transactions, prepared statements,
   `LISTEN`/`NOTIFY`, SQLSTATE errors and `COPY`. Try persistent monitor history and notifications.
   Follow with `pgmq`.
3. Build [parallel](parallel.md) on `process`. Start with a pool of PHP workers and an IPC channel.
   Try password hashing in workers. Consider ext-parallel and cross-process synchronization later.

## Later

- **HTTP.** Explore [HTTP/2 with HPACK, proxies and file transfers](http.md), CONNECT tunnels,
  a client cache, a PSR-18 bridge and WebSocket.
- **Hot reload.** If bad edits interrupt development, try `php -l` before stopping the worker.
  Keeping the old server through a failed boot would also require a readiness check and traffic handover.
  Once an application has a dev container, try a shared PhpStorm Compose configuration with Xdebug path
  mappings. Verify breakpoints after a failed launch and a fix before considering an IDE plugin.
- **I/O.** Revisit an in-memory pipe when a producer needs to feed a reader. Wait for space before
  accepting a whole write so cancellation delivers nothing and writes cannot interleave. Propagate
  writer failures to the reader and wake blocked writers when the reader closes.
- **Storage.** Add Redis with RESP3, pub/sub, a cache, distributed locks and rate limiting.
  Add `mysql` before extracting a shared SQL API. Compare the HTTP and Postgres pools before sharing one.
- **Kafka.** Track [fixes, features and release plans](kafka.md) after the [move to the task tree](../agents/imports.md).
- **Protocol clients.** Document common patterns for framing, reconnects, DSNs, errors and test services.
  Explore `nats`, `rabbitmq-stream`, `memcached`, `nsq` (TCP before lookupd), `cassandra` and `mongodb`.
- **Scheduling.** Split `cron` into a standalone parser and an async scheduler.
- **Repository cleanup.** After 2.0, mark replaced packages (`amp-bridge`, `byte-*`, `endian`, `varint`,
  `clock`, `time-span`, `sync-once`, `package-version`) abandoned on Packagist, name their replacements
  and point their READMEs to the monorepo.

## Outside the current plan

Defer gRPC, message-bus, dic, norm, modules and their dependents, including `etcd`, `ydb`,
`opentelemetry-grpc-transport`, `schema-registry` and the protobuf family. Revisit `message`,
`transaction` and `serde` with message-bus and norm.

### Not carried over

- `rpc`: grpc takes its place. `http-server-session`, `http-client-guzzle-adapter`, `mysql-dbal`: application level
  or not needed.
- Stale or niche: `quic`, `ssh`, `beanstalk`, `stomp`, `dbus`, `react-adapter`, `react-stream-adapter`.
- `injector`, `dependency-graph`: overlap with dic.
- Infrastructure: `ext-uv`, `ext-fiber`, `green-thread`,
  `windows-process-wrapper` (Windows is not supported, `agents/platform.md`), `php-cs-fixer-config`,
  `template`, the websites.

## Longer-term ideas

- **Deterministic simulation testing** (as FoundationDB, TigerBeetle): the virtual time of `async` plus an in-memory
  `net` with delays, drops, reordering and partitions, and a scheduler driven by a seed. A client (`amqp`,
  `postgres`, `nats`) runs thousands of times, a failure is replayed by its seed.
- **Observability.** Explore [live task dumps and trace exports](trace.md), [stuck runs](endless-runs.md)
  and Prometheus metrics over HTTP.
- **Other models of concurrency** on top of the task tree: lazy tasks, `select()` over operations, effects,
  transparent futures, actors: [async.md](async.md). The next stages of the event loop: [loop.md](loop.md).
- **Deadlines across services**: the time left of a cancellation passed on in HTTP and grpc headers
  (`grpc-timeout`) and as `statement_timeout` of postgres.
- **Resilience** on `async` includes a circuit breaker, a bulkhead, hedged requests and a retry policy on `Async\Backoff`.
  Use Redis or Postgres advisory locks for coordination across processes. Leader election on postgres, redis or etcd.
- **Protocols**: on `net`: SMTP, MQTT, StatsD and syslog (the first users of UDP), ClickHouse native, LDAP.
  On the HTTP client: S3 with streamed bodies, the Docker and Kubernetes APIs (a watch as an iterator), ACME
  for the certificates of the HTTP server. On the HTTP server: HTTP/3.
- **Formats** as decorators of `Reader`/`Writer`: streamed JSON, msgpack, CBOR, CSV; zstd and brotli beside zlib.
- **Application level**: a job queue with retries, a dead letter queue and idempotency on `pgmq`, `amqp`
  and `redis`; the outbox pattern (`postgres` with `amqp`), a bridge to message-bus. An application server
  on the HTTP server, `hot-reload` and `trapSignals()`, with PSR-15 and Symfony Runtime bridges.
- **Tooling**: PHPStan rules in `thesis/phpstan` for async code (a blocking call in a fiber: `sleep()`,
  network `file_get_contents()`, PDO; a task nobody awaits; the reference cycles of
  [memory.md](memory.md)). Rector rules to migrate from amphp. A documentation site and benchmarks
  against amphp, ReactPHP and Swoole.

## Open questions

1. Protobuf: wait for grpc, or rewrite it earlier as a standalone serializer?
2. Postgres: pure PHP on the wire protocol rather than ext-pgsql or pecl-pq? The benchmark says yes
   ([postgres.md](postgres.md)): typed rows 1.8 times faster than ext-pgsql, pipelining it lacks.
3. Should HTTP/2 wait for gRPC?
4. The driver of `file`: through `parallel` (the default of amphp), ext-uv, or blocking only?
