# Exception contracts

## Choosing an outcome

- Return a value for a normal outcome, especially on a hot path. Creating an exception captures a stack trace
  whose cost grows with call depth. A read at EOF returns null. An exact read that ends early throws `UnexpectedEof`.
- Use the [argument rules](php-api.md) for `TypeError` and `ValueError`. Use `LogicException` for invalid use
  of an object, such as a second start. Name a subtype when callers can act on that particular mistake.
- Give a failure of a valid operation a type the caller can catch. Use a public base class when callers can handle
  several failures together. Both sockets and HTTP bodies honor `Reader`, so callers can catch `IoException`
  for either. Expose details needed for recovery as typed fields so callers never need to parse the message.
- Keep the original exception when it already has the right meaning. Translate at a boundary when the meaning
  changes, for example a DNS failure during `Socket::connect()` becomes `ConnectFailed`. Pass the cause as `previous`
  when possible. Keep internal types out of public contracts.
- Let callers construct public failures in their tests. Keep construction internal for a runtime signal whose
  identity belongs to the runtime, such as `Cancelled`.

## Public declarations

- On the declaration that owns the contract, cover every failure a caller can encounter in supported use.
  Include delegated operations. For example, `readJson()` can fail while reading the body before JSON decoding.
  When calls share a result, check which errors reach each waiter, including failures during startup.
  For example, a waiter may receive a wrapper for `Cancelled` but get `TaskCancelled` unchanged.
  A timeout can fail while computing its deadline, before any I/O starts.
  Give each `@throws` a condition or a call that can fail. Include preconditions the types cannot express.
  Omit violations of declared types and incidental engine errors.
- An override may narrow the contract. It only lets through failures the interface allows for that call.
  If callers through the interface need to handle a new failure, change the shared contract and check its callers.
  For an open interface, say which failures depend on the implementation. Name concrete types on implementations.
- Describe the state after failure. Say whether a read consumed bytes, whether a write may have committed,
  whether the object remains usable and when retrying is safe.
- A call that yields only creates a generator. Describe failures during iteration in prose. A method that
  claims a body before returning an iterator declares the failures of the claim in `@throws`.
- Add tags inside a package where they clarify a boundary or PHPStan needs them to check a caller.

## Callbacks and cancellation

- Propagate the original callback failure unless the API explicitly handles it. Say which call delivers it.
  A transaction rethrows its callback's error after rollback. Registering a timer cannot throw its callback's error.
- Check waits from both a task and top-level code. At top level the caller drives the loop. A queued callback
  can throw through `checkpoint()` or `delay()`. A wait with no work left to complete it can throw `Deadlock`,
  for example when acquiring a held mutex. Test the public entry point, including wrappers around the wait.
- PHPStan assumes functions invoke callable arguments immediately and methods save them for later.
  Use `@param-immediately-invoked-callable $fn` on a method that calls the argument before returning, even if it
  can skip the call on a cache hit. Use `@param-later-invoked-callable $fn` on a function that saves the callback.
  For a transparent wrapper, describe propagation in prose and declare the wrapper's own failures.
- Reserve `@throws \Throwable` for an open set of failures the operation delivers. Identify the source,
  such as the error supplied to `Deferred::fail()`, a child task or middleware installed earlier.
  Keep specific outcomes visible alongside it. If the only contract is that an implementation can throw,
  explain that in prose. An exception injected into a suspended fiber is a property of suspension.
- `Thesis\Async\Cancelled` extends `\Error` and signals cancellation of the current scope. Declare it when
  an operation checks cancellation or can propagate it from a cancellable wait or yield. Say whether a fast
  path checks cancellation and what work can already have committed. A runtime-independent stream contract
  allows the event loop's cancellation error.
- Check what happens if `Group::cancelChildren()` cancels a nested call. Joining it can throw `TaskCancelled`.
  This can happen even when the caller is also cancelled. A shield defers cancellation at the caller's
  waits, and cancellation still reaches its children.
  Distinguish cancelling an entire operation from cancelling one input whose outcome it collects.
- Use `finally` for cleanup. Catch the failures the operation handles. Catch `\Throwable` when cleanup,
  supervision or reporting needs every failure. Preserve cancellation through cleanup. Never turn cancellation
  into a retryable I/O failure. `TimedOut`, `TaskCancelled` and `OnceCancelled` describe distinct outcomes.
- When cleanup fails and the caller must receive the original exception, attach the cleanup error with
  `Thesis\Suppressed::add()` before rethrowing. Use `Thesis\Suppressed::combine()` to keep the first failure
  while collecting several. Leave `previous` for the cause of an exception.

## Checks and decisions

- PHPStan checks covariance of declared throws. With implicit throws enabled, a missing tag leaves the set open.
  A partial list can make PHPStan reject a valid catch. A broad tag can hide an unrelated catch.
  For subtle contracts add a caller in the package's `types/` with a valid catch and a deliberately unrelated
  catch marked with a reason, e.g. `@phpstan-ignore catch.neverThrown (Only readJson decodes the body.)`.
  A missing diagnostic fails `make phpstan` too.
- For an unchecked exception, `reportUncheckedExceptionDeadCatch: false` only hides the diagnostic.
  In PHPStan 2.4.0 a flag set only in `catch (Cancelled)` still had type `false` after the try block when the
  call's declared throws excluded `Cancelled`. A dynamic throw type extension that included it restored `bool`.
- Rejected: a root exception for all Thesis failures or one hierarchy per package. Neither describes the
  operations that callers can recover from together.
- Rejected: requiring checked exceptions throughout the call graph. Even checking just I/O and AMQP required
  tags on internal forwarding methods. Use the missing-tag check for audits. Review public contracts by hand.
- A public-only check misses `Cancelled` behind unannotated private calls. PHPStan also accepts `@throws \Throwable`
  as covering cancellation. Rejected: tracing calls ourselves to enforce the tag. The rule would have to
  model shields, catches and deferred callbacks to tell which cancellations reach the caller.
- Use `@throws E` when a method infers `E of \Throwable` from an argument and callers benefit. PHPStan 2.4.0
  narrowed catches in that case. In a probe with `Result<E>` and `@throws E` on `unwrap()`, it still admitted
  unrelated catches for `Result<DomainFailure>`. Keep tasks and awaitables generic in the result alone.
  A task can also fail through any child.
