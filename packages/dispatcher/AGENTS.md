# thesis/dispatcher

The dispatcher routes events by the type of each listener's first parameter. See the [API](README.md#listeners).
Read [listeners.md](agents/listeners.md) before changing how the dispatcher registers, validates, matches
or calls listeners and subscribers, or how PHPStan checks their signatures.

## Invariants that must not be broken

- Keep source and tests compatible with PHP 8.4+. PHPStan and Rector use the monorepo's PHP 8.6 and can miss
  newer syntax or APIs. Run `make test-alone P=dispatcher` on 8.4 and 8.5. If a Rector 8.5 rule rewrites this code,
  add a `RectorSkip` to the manifest. See [dependencies in isolated tests](../../agents/manifests.md#dependencies).
- Keep `dispatch()` to one lookup of `$listenersByClass[$event::class]` and the listener calls.
  The constructor parses and checks types once (`Internal\Listener::of()`). Resolve listeners on the first
  event or lookup (`listens()`, including calls through `for()`). Never reflect or match types per event.
  Event classes are unknown at construction. An interface listener must also receive events of classes
  loaded later, including anonymous classes.
- The constructor fixes listener order. Immutability rules out additions during dispatch and keeps
  the table valid. A listener can dispatch another event with a nested call. Its listeners run before
  the next listener of the outer event.
- `resolve()` never suspends, so concurrent dispatches see a consistent table even when a listener suspends.
  The caller may forbid suspension. For example, thesis/async calls trace listeners inside a wait.

## Decisions

- Rejected: PHP 8.2, like thesis/time. [thesis/formatter](../formatter/AGENTS.md) and
  [thesis/source-location](../source-location/AGENTS.md) require 8.4. Nobody below 8.4 has asked for the dispatcher.
  Its own code would need only loops in place of `array_any()` and `array_all()`.
- Keep `Thesis\Dispatcher` from the older package to avoid repeating the name in `Thesis\Dispatcher\Dispatcher`.
  The manifest sets `rootEntry: true`. Put `Internal\` and test fixtures under `Thesis\Dispatcher\`.
- Rejected: PSR-14 in the core. `StoppableEventInterface` makes the order of listeners part of their meaning and
  costs a check per listener, `dispatch(): object` serves mutable events, and nobody needs a foreign provider
  or dispatcher yet. A bridge is a separate package over `listens()` and the same resolution when someone does.
- Rejected: calling events hooks. A caller declares a hook with a fixed signature. A hook can often change
  the outcome by returning a value or cancelling. Here observers receive events of any matching class and
  return nothing, as the names in PSR-14, Symfony and Laravel suggest. A package may call its extension points
  hooks in its own docs. The objects stay events. Changing the outcome needs a different callback mechanism.
- Rejected: queuing nested events until after the outer listeners finish. Inside a listener, `dispatch()` would
  return before delivery. Outside, it would return afterwards. Inner exceptions would leave the outer `dispatch()`.
  Listeners can suspend, so tracking the outer dispatch would add a flag per fiber to the hot path.
  Rejected: a depth limit. A counter and a `try` per event would guard against a mistake that fails on its first run.
- Rejected: priorities until someone needs them. They could put a listener that dispatches after listeners of
  both events. For now the [nested event rule](README.md#nested-events) suffices. Packages would have to agree
  on numbers, making order part of a listener's meaning. If order becomes a trap, consider two phases with
  dispatching listeners last.
- Rejected: bypassing the `listens()` cache for undeclared classes. It takes a `class-string` and `is_a()`
  autoloads it. Only a class declared later by `eval()` or a condition could be cached incorrectly.
  A `class_exists()` check per miss would cover a case the type already excludes.
- Rejected: collecting the exceptions of all the listeners. The dispatcher propagates the first exception
  and skips the remaining listeners, so the error points directly to the listener that threw it.
