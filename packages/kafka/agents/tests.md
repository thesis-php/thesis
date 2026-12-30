# Kafka integration tests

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
