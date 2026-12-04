<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Tests;

use Testo\Assert;
use Thesis\Async\Event\TaskEvent;
use Thesis\Dispatcher;
use Thesis\Dispatcher\Subscriber;

/**
 * The events of the `@phpstan-sealed` list of `Event` that the dispatcher does not give to the subscriber.
 * PHPStan keeps that list complete: a class not in it cannot implement `Event`.
 *
 * @return list<string>
 */
function unheardEvents(Subscriber $subscriber): array
{
    $dispatcher = new Dispatcher([$subscriber]);
    $doc = new \ReflectionClass(TaskEvent::class)->getDocComment();

    if ($doc === false || preg_match('/@phpstan-sealed\h+(\S+)/', $doc, $matches) !== 1) {
        throw new \LogicException('Event has no @phpstan-sealed list.');
    }

    $unheard = [];

    foreach (explode('|', $matches[1]) as $name) {
        $class = 'Thesis\Async\Event\\' . $name;

        if (!class_exists($class) || !$dispatcher->listens($class)) {
            $unheard[] = $class;
        }
    }

    return $unheard;
}

/**
 * What $fn throws, for a program whose failure must not end the observation around it.
 *
 * @param callable(): mixed $fn
 */
function thrown(callable $fn): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $exception) {
        return $exception;
    }

    Assert::fail('Nothing was thrown.');
}
