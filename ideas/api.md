# Open API questions

- Should `Amqp\ConnectionFailed` follow `Net\ConnectFailed` or stay paired with `Amqp\ConnectionClosed`?
  Check whether callers need to distinguish a failed transport connection from a failed AMQP handshake.
- Should callers be able to construct library exceptions in their own tests? Compare the `@internal`
  constructors of `Async\TimedOut` and `Async\TaskCancelled` with the public constructor of `Amqp\ChannelClosed`.
