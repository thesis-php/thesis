# Open API questions

- Should `Amqp\ConnectionFailed` follow `Net\ConnectFailed` or stay paired with `Amqp\ConnectionClosed`?
  Check whether callers need to distinguish a failed transport connection from a failed AMQP handshake.
