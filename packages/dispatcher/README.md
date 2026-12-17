<!-- #region title -->
# Thesis Dispatcher
<!-- #endregion title -->

<!-- #region description -->
Dispatches events based on listener parameter types.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/dispatcher/php)](https://packagist.org/packages/thesis/dispatcher)
[![Release](https://img.shields.io/github/v/release/thesis-php/dispatcher)](https://github.com/thesis-php/dispatcher/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/dispatcher/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=dispatcher)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/dispatcher/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Ddispatcher)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=dispatcher)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/dispatcher/)

> This read-only repository mirrors
> [`packages/dispatcher`](https://github.com/thesis-php/thesis/tree/main/packages/dispatcher).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

```php
use Thesis\Dispatcher;

final readonly class UserRegistered
{
    public function __construct(
        public string $email,
    ) {}
}

$announce = static function (UserRegistered $event) {
    echo "Registered {$event->email}\n";
};

$dispatcher = new Dispatcher([$announce]);
// Registered ada@example.com
$dispatcher->dispatch(new UserRegistered('ada@example.com'));
```

## Installation

```shell
composer require thesis/dispatcher
```

## Listeners

Pass any iterable of listeners to the constructor. It uses iteration order and ignores keys. A listener can be a
closure, an invokable object, or a method such as `$mailer->welcome(...)`. To change the set of listeners, create
a new dispatcher.

| First parameter type | Events the listener receives |
| --- | --- |
| `UserRegistered` | Instances of that class, including subclasses if the class allows them |
| `DomainEvent` (interface) | Instances of any class implementing the interface |
| `DomainEvent\|Auditable` | Events matching either type, once even if both match |
| `DomainEvent&Auditable` | Events matching both types |
| `(DomainEvent&Auditable)\|AuditRequested` | Events matching both interfaces or the named class |
| `object`, `mixed`, or no type | Every event |

In a method signature, `self` refers to the declaring class and `parent` to its parent.

The dispatcher finds the matching listeners once per event class and reuses that list for dispatch and lookup.

## Subscribers

Implement `Thesis\Dispatcher\Subscriber` to keep several listeners on one object. Pass the subscriber alongside
ordinary listeners. The constructor calls its `listeners()` method once and inserts the returned callables at that
position, in order. This also applies to invokable subscribers.

```php
use Thesis\Dispatcher\Subscriber;

final readonly class EmailVerified
{
    public function __construct(
        public string $email,
    ) {}
}

final class RegistrationCounts implements Subscriber
{
    public int $registered = 0;

    public int $verified = 0;

    public function listeners(): iterable
    {
        yield $this->onRegistered(...);
        yield $this->onVerified(...);
    }

    private function onRegistered(UserRegistered $event): void
    {
        ++$this->registered;
    }

    private function onVerified(EmailVerified $event): void
    {
        ++$this->verified;
    }
}

$counts = new RegistrationCounts();
$dispatcher = new Dispatcher([$counts, $announce]);
```

## Nested events

```php
static function (EmailVerified $event, Dispatcher $dispatcher) {
    $dispatcher->dispatch(new UserRegistered($event->email));
};
```

The nested event reaches its listeners before dispatch of the original event continues.

## Efficient dispatching

```php
final readonly class RegistrationEvents
{
    private ?Dispatcher $registered;

    private ?Dispatcher $verified;

    public function __construct(Dispatcher $dispatcher)
    {
        $this->registered = $dispatcher->for(UserRegistered::class);
        $this->verified = $dispatcher->for(EmailVerified::class);
    }

    public function registered(string $email): void
    {
        $this->registered?->dispatch(new UserRegistered($email));
    }

    public function verified(string $email): void
    {
        $this->verified?->dispatch(new EmailVerified($email));
    }
}
```

The constructor checks each event class once. Each property holds the same dispatcher if that event has a listener,
or `null` otherwise. With `null`, PHP skips the call and the event construction.

For a one-off check, `$dispatcher->listens(UserRegistered::class)` returns a boolean. Pass several classes to `for()`
to get the dispatcher if any of them has a listener. With no arguments, `for()` returns `null`.

## Errors

The constructor throws [`ValueError`](https://www.php.net/ValueError) when a listener
has no event parameter, takes it by reference, or makes it variadic. Use a type from the table above. Nullable
declarations, scalar types, and unknown class or interface names are rejected. A listener cannot be a generator
because calling it would leave its body unexecuted.

The constructor checks only the event parameter. Every call supplies two arguments, the event and the dispatcher.
A listener written in PHP can omit the second parameter. Wrap a built-in callable that accepts only one argument
in a closure. If you declare parameters after the dispatcher, make them optional.

If a listener throws, `dispatch()` propagates the exception and skips the remaining listeners. If a listener
suspends the current fiber, dispatch resumes with it and the next listener runs after it returns.

## PSR-14

Thesis uses events as notifications. A welcome email listener and an audit listener can both observe
`UserRegistered`. If either could stop delivery, their registration order would decide whether the other
ever heard about the registration.

[PSR-14](https://www.php-fig.org/psr/psr-14/) requires support for stoppable events and returns the event
to the caller so listeners can pass information back through it. Thesis leaves those features out:
`dispatch()` returns `void`, and events carry no flag for stopping delivery. Code that needs PSR-14
interoperability can provide it in a separate adapter.
