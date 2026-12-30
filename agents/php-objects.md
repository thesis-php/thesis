# PHP classes and state

- Use `#[\Override]` only on methods that override a concrete method from PHP or a dependency outside the monorepo.
- Use `Thesis\Async\NonCopyable` for handles that must reject both cloning and serialization.
  It adds no state and allows a separate base class. Do not use other traits.
  Related classes can share behavior in an abstract base class.

- `readonly` wherever possible: `final readonly class` for immutable classes, `readonly` on individual properties
  for partially mutable ones and for a class with a `get` hook (PHP forbids hooks on `readonly` properties).
- A value without arguments that is an attribute of the object is a property, a method is for work.
  A property depends only on the state of the object, does not wait, change anything, do I/O or throw,
  and two reads with no change between give the same value: `$package->path`, `$socket->isClosed`.
  Whether it is stored or computed by a `get` hook is hidden from the caller and may change. A method waits
  (`awaitReadable()`), changes state (`next()`), may throw (`Changelog::top()`), depends on the clock, the fiber
  or the environment (`remaining()`, `ScopedValue::get()`), creates something new on each call (`Git::catFile()`)
  or converts (`toString()`). Name a property with a noun or an adjective and a method with a verb.
  For boolean properties, follow the [naming rules](php-api.md) for state and options.
  Keep a method where PHP or an interface requires one. An enum has no properties (`ReplyCode::isHardError()`),
  a static property has no hooks and `Countable` requires `count()`.
- Named typed properties instead of id-indexed arrays (`$this->values[0]`).
  Use an array only for genuinely dynamic sets.
- No setters: writing a value is assigning a property. A property anyone may change with nothing to check
  is plain `public` (`$clock->now = $time`, not `$clock->set($time)`), one that changes only inside is
  `public private(set)` instead of a getter, one that never changes is `readonly`. A `set` hook is only
  for checking or normalizing on write. A method is for an operation with a meaning of its own
  (`advance($duration)`), for writing that waits (it may suspend the fiber) or returns something,
  and where an interface requires it.
- When a constructor stores an internal implementation and a public `get` hook exposes its interface,
  store the object in a private property typed with the concrete class. Make the public property virtual.
  Assigning the implementation directly to the public property in the constructor can make PhpStorm
  suggest each method twice and show methods outside the interface. See
  [thesis-php/thesis#8](https://github.com/thesis-php/thesis/issues/8).
- When copying an object with changes to some of its properties, prefer `clone($object, ['name' => $value])`
  over `new`. Only the changed properties are named. On PHP 8.6, Tally counted 40% fewer instructions
  when changing one of four integer properties. Avoid `withX()` methods and separate assignments after `clone`.
  A `readonly` property is implicitly
  `protected(set)`, so for `clone()` from outside the class declare it `public public(set)`: it stays readonly
  (written once per object), only the copy may be made anywhere (`Thesis\Amqp\Message`).
  The array costs an allocation: a hot path keeps `clone` and assignments if a benchmark says so (`Buffer::slice()`).
- A method that doesn't use `$this` is `static` and is called via `self::`, in hand-written and generated code alike.
  Exceptions only where the language forbids it: interface implementations and overrides of instance methods.
- No static classes that pass complex state between their methods (the same arguments to every method,
  accumulators by reference). Write an object-function instead: a static entry point that creates a private
  instance, keeps the state in its properties and returns the result, e.g. `Validator::validate($monorepo)`.
- State that only one function needs (a memoized value, a cache, a lazily created instance) is a `static` variable
  inside that function, not a static property: it sits next to the only code that uses it, and since PHP 8.3
  it is initialized with any expression. A static property is only for state shared by several methods.
- When memoizing a value or changing other state shared by fibers, synchronize the whole operation if it can
  suspend between checking the state and storing the result. For example, keep one `Thesis\Async\Once` per
  lazily initialized value and have every caller await it. For competing state changes, use the same mutex
  from the first check through the update. AMQP's `confirmSelect()` and `txSelect()` share a mutex across the
  mode check, the wait for the broker's reply and the assignment. The RPC mutex alone let both fibers check
  the old mode before either recorded the new one.

## Functions, methods and constructors

- Give each operation one public entry point. Choose it based on who owns the operation. A function that
  only forwards to a public static method leaves two signatures and failure contracts to maintain.
- Use an instance method when an existing object owns the state or resource. This includes issuing another
  object. A semaphore grants a permit through `$semaphore->acquire()`, and a server accepts a socket through
  `$server->accept()`. The return type alone does not tell you where the operation belongs.
- Use a static method when the operation belongs to the type itself. `Gzip::isSupported()` reports whether
  the codec is available.
- Use a function when no single type owns the operation. Examples include working with the current task
  (`delay()`), coordinating several tasks (`race()`), accessing a process stream (`stdout()`) and extending
  a type outside Thesis (`ms()` returns a PHP `Time\Duration`). Use a namespace to group related functions.
- If only one class uses a helper, make it a private method of that class. Use an internal function for a helper
  shared by several classes or used by API functions. If related internal operations need helpers of their
  own, group them in a class with `private static` helpers, as in `Amqp\Internal\Protocol\Fields`.
  PHP has no private functions.
- Choose how callers create an `@api` object by what the call tells them. Use public `__construct` when the class
  name and arguments make the operation clear. `new Dispatcher($listeners)` checks and prepares its listeners.
  `new Stream($resource)` takes ownership of an open resource and sets it up for non-blocking use.
  Use a static named constructor when its name adds information, such as the source of the data, the resource it opens,
  or the mode it selects. For example, `Socket::connect()` opens a TCP connection and `Socket::pair()` creates
  two connected Unix sockets. A class can offer both `new` and named constructors for distinct operations.
  Make `__construct` private when callers should always use a named constructor. When only the package
  creates an `@api` object, follow the [rules for public members](php-api.md#public-members-of-api-types).
  For internal classes and `@internal` constructors, choose the form that suits their callers.
- Promote a constructor parameter stored directly as a property only when the parameter and the property have the
  same type, including PHPDoc types. When the types differ, declare the property separately and assign it in
  `__construct`. For example, `Stream` takes a `resource` but stores a `?resource` so it can clear it on close.
  Document promoted properties with `@param` on `__construct`. When a named constructor prepares the property values,
  pass them to `__construct` in their final form.
- Static constructors go before property declarations and other methods. The destructor goes last.
  The constructor body uses its parameters, not the promoted properties (`$x`, not `$this->x`) where possible.

## Decisions

- Rejected: methods for derived values to keep a class `readonly`: the same kind of value was a property in one
  class and a method in another, and turning a stored value into a computed one changed the API.
  The API decides, not the modifier of the class.
