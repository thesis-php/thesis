# Kafka connections

## The task tree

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

## Requests and time limits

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
