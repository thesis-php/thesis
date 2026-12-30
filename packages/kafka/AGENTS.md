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

## Topics

Read each relevant topic before changing or reviewing the package.

- [Connections](agents/connections.md) for background tasks, cancellation, broker requests and time limits.
- [Producer](agents/producer.md) for batching, delivery, idempotence, transactions and read-committed filtering.
- [Consumer](agents/consumer.md) for partition positions, group membership and commits.
- [Protocol](agents/protocol.md) for compression, encoding, decoding and code generation.
- [Tests](agents/tests.md) for integration scenarios, broker setup and task cleanup.

## Errors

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
- TLS is `Thesis\Net\ClientTls` in `Config::$tls`. The `Config\TLSConfig` of the older package is gone.
- Not carried over from the older repository: its journal of tasks (`docs/journal/`), its skills and its CI.
  The open tasks are in `ideas/kafka.md`.
