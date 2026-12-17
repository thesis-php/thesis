# PHP declarations and API contracts

- A Thesis API can restrict how callers use it. When an edge case complicates the implementation or slows
  common calls, first ask what the caller needs and whether an existing API already covers it. If it does,
  document the restriction and the supported way to meet that need in the package README.
  For example, async supports calling `Deferred::complete()` from an `onSignal()` callback between tasks.
  Calling it directly from a `pcntl_signal()` handler is unsupported because it could interrupt a queue update.
  This lets the loop use an ordinary FIFO without handling reentrant writes during that update.

## Updating callers

- When changing a public API, find its callers and update them in the same change. Start with the namespace
  (`grep -rl 'Thesis\\Async\\' packages/*/src`), then check tests, tools and examples. Atomic changes across
  packages are why we have a monorepo. Check the [changelog](changelogs.md).
- Express types in the package's PHPDoc wherever generics allow it. `thesis/phpstan` knows functions by
  name and semantics and adds precision PHPDoc cannot express, such as a type per key of `all()`.
  If a function it describes changes, update the extension too. Run `make phpstan P=phpstan` for its `types/` fixtures.

## Names

- Use a boolean property for a fact the object can report without waiting or doing I/O. Choose the prefix
  by meaning. Use `is...` for state (`$task->isDone`), `has...` for presence (`$children->hasTasks`),
  `can...` for what the object can do (`$connection->canAcceptNextRequest`) and `may...` for a possibility
  (`$body->mayHaveTrailers`). Name boolean options after the action they control (`$verifyPeer`, `$reconnect`).
  Keep field names defined by a protocol or file format.
- Use `await()` when a method only waits for the result of the operation the object represents.
  Every public type that exposes its result through `await()` implements `Thesis\Async\Awaitable<T>`,
  where `T` is the result type. This includes lazy operations such as `Once<T>`.
- Use `await...` to wait for a specific event or condition (`awaitReadable()`) and `on...` to register a callback
  (`onReadable()`). This tells callers whether the current task may suspend or can continue after registration.
  Keep names such as `read()`, `write()` and `accept()` when waiting is just part of the operation.
  Add only the forms callers need.
- In a keyed collection, `get($key)` may return null for a missing key. If a key can hold several values,
  `all($key)` returns them in order and returns an empty list for a missing key.
  When null is a stored value, `get($key, $default)` lets callers distinguish it from a missing key.

## Symbol visibility

- Every top-level symbol (class, interface, trait, enum, function, constant) in `src/` is marked either `@api`
  or `@internal` in its PHPDoc, never both. An `Internal` namespace contains only internal symbols, so callers can
  recognize private implementation details by name. Put each internal symbol in the `Internal` namespace
  of the package or component that owns it. A wholly internal subsystem
  can have its own namespace under that `Internal`. When several components share an internal symbol,
  place it under their nearest common owner. Rejected: mirroring the public component tree under a single
  package-wide `Internal`, which separates a component from its implementation.
- For public symbols use the package namespace. Read [namespaces](package-layout.md#namespaces) for
  root entry points, variants and test layout.

## Types and arguments

- Keep union members in the same order in PHP and PHPDoc. Among classes, put the main case first
  (`RouteMatch|MethodNotAllowed`).
- PHPStan (`level: max`, strict rules) is part of the contract. PHPDoc constraints such as `non-empty-array`
  or `positive-int` need no runtime guards or tests for violations. In review, tighten weak types.
  Validate external data at the boundary. A JSON decoder checks that a class name is a non-empty string
  before passing it to a constructor that declares `non-empty-string`.
- When the argument has the expected type but its value or combination with another argument is invalid,
  throw `\ValueError`. For a type PHP cannot declare, such as an open stream resource, throw `\TypeError`.
  An implementation follows the exception contract of its interface.
- Use `@var` on a namespace-level constant to declare its type, including the key and value types of a `WeakMap`.
  The monorepo PHPStan extension reads the annotation. PHPStan's `dynamicConstantNames` skips object values.
- Document a method or property in the interface or parent class that defines its contract. An override inherits
  that PHPDoc. Keep only details specific to the override and type annotations that PHPStan needs there. For
  example, it needs the type arguments on a concrete `Generator` when the inherited return type is `Traversable`.
  An override accepts every input and state the contract allows.
- Mark functions and methods that take a variadic list (`awaitSignal(SIGINT, SIGTERM)`) with
  `@no-named-arguments`. PHP uses argument names as keys and PHPStan then flags the call.
  Accept names only when the keys have meaning (`...$options`).
- For a parameter only called or captured by a closure, use `callable` with a signature (`callable(T): void`)
  in public and internal code. This accepts invokable objects and `[$object, 'method']` and avoids `$fn(...)`
  when forwarding. Use `\Closure` for return values, properties (PHP forbids `callable` there and converting
  inside costs the same allocation), `instanceof` checks and identity comparisons. For example, `onSignal()`
  uses `spl_object_id()` to call the same handler only once per signal delivery.
- Use `Time\Duration` for public timeouts, delays, TTLs and intervals. Convert with `thesis/time`
  (`sec(5)`, `ms(250)`, `toSecFloat()`). Never accept or return bare `int` or `float` seconds or milliseconds
  or `float|Duration`. Numeric units rely on convention and narrowing a union later would break callers.
  Internally, use integer nanoseconds. They cost as little as floats and convert exactly with `ns()`
  and `toNs()` within range. A `Duration` costs an allocation per operation. Convert at the boundary
  to the units the underlying API takes (e.g. `$ns / 1e9` for float seconds).

## Public members of `@api` types

- By default, every public method, property and constant on an `@api` type is part of the supported API.
  `@internal` excludes a member from that contract, but PHP still lets anyone use it.
- Start with what application code needs to do. Expose that operation and keep the implementation private.
  For example, `Socket::fromTcpStream()` and `Socket::fromUnixStream()` share a private `create()`.
- If only the package needs the member, keep it private or move the work to the type that owns the state.
  Test the result through the public API. For example, the event loop builds the deadlock report.
  Trigger a deadlock and check the report in the exception.
- Decide separately who creates an object and what callers can do with it. When another class in the
  package needs extra operations on the object after construction, expose the caller's operations through
  an `@api` interface and keep the rest on the `Internal` implementation. For example, callers can await
  or cancel a `Task`. The loop also needs to run it.
- Keep a public `@internal` member only when another type in the package needs access and hiding it would
  add an otherwise unnecessary abstraction or a measured cost. For example, only a permit pool creates
  a `Lock`. An interface just to hide its constructor would duplicate the rest of the class's public API.
  Record the reason for the exception in the package's `AGENTS.md`.
