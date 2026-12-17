# Server handlers

## Context and middleware

- The base `Context` shares the server’s error handler and dispatcher.
  `Context::with()` binds a value by key identity in a derived context. The caller keeps the key alive
  while any context holds its binding. `Context::get()` returns the key’s default when absent.
  `Context::has()` reports explicit bindings, including null. `ContextKey<T>` is invariant because `with()`
  accepts values of `T` and `get()` returns them.
- Server middleware delegates with `$pipeline->proceed()`. It can call again after the previous call returns or throws.
  Each call passes the original request and defaults to the context received by that layer. Reject overlapping
  calls to the same continuation and expire it when its own `handle()` exits. A public `Server\Middleware\Pipeline`
  wraps any handler and keeps delegation state local to each middleware invocation. Rejected: passing one mutable
  cursor to every layer. If an inner layer returns early, a second call from the outer layer could skip it.
- `Server\Middleware\Pipeline::wrap()` returns the original callable for an empty iterable. Collect middleware once in
  iteration order, including values with repeated keys.
- Allocate one continuation per middleware invocation.
  Comparing `9ffb998` with the initial `Next` in `d30cffb`, Tally on PHP 8.6 aarch64 measured 0 B of extra peak
  memory instead of 160 B for the empty pipeline. In ten alternating pairs with CLI OPcache off, its median
  dispatch time fell from 390 ns to 186 ns. Four layers over an in-memory HTTP/1 connection showed no clear time gain.
- Server retries preserve the request's body handoff. Keep incoming bodies streaming. Once a layer takes the body,
  calling that layer again cannot give it a fresh reader.
  Retry work that uses a decoded DTO after deserialization, where the caller can account for side effects.
- `Cors` wraps any handler. For a route-specific policy, register OPTIONS on the same path so preflights reach it.

## Events and logging

- Resolve `RequestStarted`, `RequestEnded`, `ConnectionAccepted` and `ConnectionClosed` once per listener
  with `Dispatcher::for()`. Dispatch error events directly when the error occurs.
  The router checks for listeners before creating `RouteMatched`.
  `RequestStarted`, `RouteMatched` and `RequestEnded` carry the same request object.
- `Server\Log` and `Server\AccessLog` subscribe independently to server events and request events respectively.
- `RequestEnded` exposes the response selected for writing even if the write fails.
  Cancellation before selection leaves it null. Close the decoded request body before dispatching the event,
  even after an echo. Dispatch the event even if closing either body throws after the write.
  In that case `RequestEnded::$isResponseWritten` stays true.
- Report a connection subscriber failure within that connection.
  A failing subscriber to a close or failure event ends dispatch there. Report both errors through PHP's
  error log once because dispatching another event could call the same subscriber. Cancellation still propagates.

## Error responses

- Configure the error handler on the server. Middleware and the router share the configured `ErrorHandler`
  through `Context::$errorHandler`. HTML is the default.
  The JSON handler uses RFC 9457 with the implicit `about:blank` type and omits the title
  when the status has no known reason phrase. Both formats expose only the status and its reason phrase.
  The router owns `Allow`. Error handlers format responses before the final head. If formatting a 500 fails,
  preserve the original failure for `ConnectionHandlingFailed` and attempt an empty 500 only before writing starts.
  Attach formatting, write and body cleanup errors to that failure with `Thesis\Suppressed`. Propagate cancellation.
