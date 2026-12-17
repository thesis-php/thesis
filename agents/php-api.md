# PHP declarations and API contracts

- A Thesis API can restrict how callers use it. When an edge case complicates the implementation or slows
  common calls, first ask what the caller needs and whether an existing API already covers it. If it does,
  document the restriction and the supported way to meet that need in the package README.
  For example, async supports calling `Deferred::complete()` from an `onSignal()` callback between tasks.
  Calling it directly from a `pcntl_signal()` handler is unsupported because it could interrupt a queue update.
  This lets the loop use an ordinary FIFO without handling reentrant writes during that update.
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
- Every top-level symbol (class, interface, trait, enum, function, constant) in `src/` is marked either `@api`
  or `@internal` in its PHPDoc, never both. An `Internal` namespace contains only internal symbols, so callers can
  recognize private implementation details by name. Put each internal symbol in the `Internal` namespace
  of the package or component that owns it. A wholly internal subsystem
  can have its own namespace under that `Internal`. When several components share an internal symbol,
  place it under their nearest common owner. Rejected: mirroring the public component tree under a single
  package-wide `Internal`, which separates a component from its implementation.
- Public symbols normally live in `Thesis\<Name>\`. A package whose main entry point is named after the package
  may expose it in `Thesis\`, for example `Thesis\Dispatcher` or `Thesis\exceptionally()`.
  A root function may have public variants alongside it when they perform the same operation and their names
  start with the full entry point name, as in `exceptionally()` and `exceptionallyIfReported()`.
  All packages share `Thesis\`, so check variant names for collisions. Independent operations belong in the
  package namespace, as in `Thesis\Async\`. The entry point's test may live in the root (`Thesis\DispatcherTest`).
  Keep internals, test helpers and fixtures under the package namespace. See `manifests.md` for the layout.
- Keep union members in the same order in PHP and PHPDoc. Among classes, put the main case first
  (`RouteMatch|MethodNotAllowed`).
- In a keyed collection, `get($key)` may return null for a missing key. If a key can hold several values,
  `all($key)` returns them in order and returns an empty list for a missing key.
  When null is a stored value, `get($key, $default)` lets callers distinguish it from a missing key.
- PHPStan (`level: max`, strict rules) is part of the contract. A constraint expressed in a PHPDoc type
  (`non-empty-array`, `positive-int`, ...) needs no runtime guard and no test for violating it.
  Don't flag "PHPDoc isn't enforced at runtime" in reviews: tighten the type instead.
  Validate external data where it enters typed code. For example, a JSON decoder checks that a recorded class name
  is a non-empty string before passing it to a constructor that declares `non-empty-string`.
- When the argument has the expected type but its value or combination with another argument is invalid,
  throw `\ValueError`. For a type PHP cannot declare, such as an open stream resource, throw `\TypeError`.
  An implementation follows the exception contract of its interface.
- Use `@var` on a namespace-level constant to declare its type, including the key and value types of a `WeakMap`.
  The monorepo PHPStan extension reads the annotation. PHPStan's `dynamicConstantNames` skips object values.
- Document a method or property in the interface or parent class that defines its contract. An override inherits
  that PHPDoc. Keep only details specific to the override and type annotations that PHPStan needs there. For
  example, it needs the type arguments on a concrete `Generator` when the inherited return type is `Traversable`.
  An override accepts every input and state the contract allows.
- A function or method with a variadic parameter whose values are a list, not options by name
  (`awaitSignal(SIGINT, SIGTERM)`), is marked `@no-named-arguments`: PHP would put
  a named argument into the array under its name as a key, and PHPStan then reports such a call.
  Without the tag a variadic parameter takes names only where they mean something (`...$options`).
- A parameter that is only called or captured by a closure is `callable` with a signature (`callable(T): void`),
  not `Closure`, in a public API and inside alike: users may pass invokable objects, `[$object, 'method']`
  and the like, and a callable passed on needs no `$fn(...)` on the way. `\Closure` stays where the value is
  stored in a property (PHP has no `callable` property type, a conversion inside costs the same allocation),
  compared by identity (`spl_object_id()`, the handler that `offSignal()` removes), told apart by `instanceof`
  (a task from a `Callback` in the microtasks of `Loop`), and as a return type.
- A duration in a public API (a timeout, a delay, a TTL, an interval) is `Time\Duration`, created and converted
  with the functions of `thesis/time` (`sec(5)`, `ms(250)`, `toSecFloat()`). Never a bare `int`/`float` of seconds
  or milliseconds, and never `float|Duration`: the unit of a number is only a convention, and a union can be widened
  later but not narrowed. Inside, time is `int` nanoseconds: exact like `Duration` (`ns()`/`toNs()` convert
  without a loss) and as cheap as a float, while a `Duration` object costs an allocation per operation.
  Convert at the boundary to what the underlying API takes (float seconds: `$ns / 1e9`).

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
