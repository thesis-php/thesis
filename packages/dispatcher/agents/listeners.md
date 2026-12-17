# Listener signatures and registration

## Calls and validation

- Keep types in disjunctive normal form (`(A&B)|C` becomes `[[A, B], [C]]`, `null` matches every event).
  Classes, unions, intersections and DNF types use the same matching logic. Add a listener once per class
  even when more than one of its types matches.
- Always call `$listener($event, $this)`. Never inspect the second parameter or decide per listener.
  The constructor and `Subscriber::listeners()` use the [type contract](../../../agents/php-api.md)
  `callable(never, self): void` for parameters after the event. The constructor checks only the event parameter.
- An error names the listener or its parameter through thesis/formatter, never by hand.
- Reject listeners whose bodies would never execute, including generators, even with a valid event parameter.
  A `?object` parameter reflects as a `ReflectionNamedType` named `object`. A check by name alone would accept it
  for every event. Of the declared types, only `mixed` allows `null` and still means every event.
- Keep the change from `InvalidArgumentException` to `ValueError` for invalid listeners in the 0.4 series.
  The constructor accepts the same listeners. The changelog records which error callers should catch.
- Rejected: stripping `null` from `?A`. The dispatcher never passes `null`, so a nullable listener type is a mistake.
  Rejected: excluding intersections and DNF types. In normal form they cost nothing extra.

## PHPStan and argument counts

- PHPStan still infers `never` for `$event` in `static function (Foo $event)` written inside `new Dispatcher([...])`.
  It takes `never` from the constructor's `callable(never, self): void` and reports every use (`cast.useless`).
  To preserve the declared type, assign the closure to a variable first (as in the tests of thesis/async
  and thesis/async-trace) or write it in `Subscriber::listeners()`. PHPStan also accepts a method taking one
  listener with `@template T of object` and `callable(T, self): void`. This preserves the type and checks the
  parameters after the event. A single template for the whole call cannot do both for an iterable.
  Rejected: `callable-string|callable-array|object`, a type without a signature. The closure
  keeps its type, but `checkMissingCallableSignature` reports the type itself, and PHPStan reads `callable-array`
  as `callable(): mixed`, which rejects `[$object, 'method']` with a parameter.
- PHPStan accepts an internal function that declares one parameter (`$queue->push(...)`) as a listener.
  The first event throws `ArgumentCountError`. User functions ignore the extra argument. Internal functions reject it.

## Registration

- Keep the constructor's `iterable` of listeners. It accepts containers' tagged services without requiring an array.
  With `callable ...$listeners`, a future option would have to precede the variadic parameter and break every call.
- A listener that derives events (for example, a thesis/async-trace tool reporting its findings) needs the dispatcher
  that holds it. An immutable dispatcher cannot go into its own listener's constructor. Pass it as the second
  argument to every listener. Rejected: passing it only to a listener whose second
  parameter is typed `Thesis\Dispatcher` (reflection per listener and a wrapper closure in the table that holds
  the dispatcher, a cycle), a constructor that takes a factory of listeners `fn(Dispatcher $self) => [...]`
  (`$this` leaves the constructor half-built), a listener that returns events (a check per call and a change
  to the [observer contract](../AGENTS.md#decisions)).

## Subscribers

- Pass objects with several listeners directly to the constructor, as in `new Dispatcher([$tool, $listener])`.
  `Subscriber::listeners()` keeps callers independent of whether an object provides one callable or several,
  so a class can switch between the two without breaking callers. Never call the subscriber itself, even if
  invokable. Its settings may legitimately disable all listeners.
- Use `yield` to expose private listener methods without making them public API. PHPStan checks each callable
  against the return type of `listeners()` and reports a forgotten method as `method.unused`.
- Rejected: discovering methods marked `#[Listener]` by reflection as in 0.3.0. Attributes suit containers
  that scan classes. For objects passed by hand we needed a `thesis/phpstan` rule to check public, concrete
  methods with the dispatcher as the second parameter. A missing attribute silently disabled a listener.
  The rejected ways to register marked objects had their own costs.
  - `[...listenersOf(new BlockingDetector()), $print]` exposed the implementation at every use, and a tool
    that produces reports always appeared next to a listener for them.
  - Accepting any `object` and looking for attributes lost PHPStan checks. `callable|object` accepts closures
    and invokable objects with any signature.
  - An empty marker interface could disagree with the attributes.
- Rejected: `Dispatcher::with()` for components that register their own subscribers. Each component gets a separate
  dispatcher, so a subscriber added by one component misses events dispatched through another component's copy.
- Rejected: `withListener()` and `withSubscriber()`. The types are precise but force callers to know which
  role each class plays. Rejected: an invokable object with a `match` over events (hides what it listens to)
  and listing `$object->onX(...)` where the dispatcher is built (far from the methods).
- Rejected: `subscribe()` and unsubscribing as in 0.2. The table was mutable, registration during dispatch
  could trigger a call in that dispatch and only final classes worked. Let a listener check whether to stop.
  When the listener set changes, create a new dispatcher.
