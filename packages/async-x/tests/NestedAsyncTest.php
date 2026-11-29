<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use const Thesis\Time\ZERO;

#[Test]
final class NestedAsyncTest
{
    public function spawnedTaskOwnsItsNestedGroupAfterSuspension(): void
    {
        $events = [];
        task(static function (Group $root) use (&$events) {
            $caller = $root->task(static function () use (&$events) {
                delay(ZERO);

                task(static function () use (&$events) {
                    delay(ZERO);
                    $events[] = 'child finished';
                });
            });

            $caller->await();
            $events[] = 'caller joined';
        })->await();

        Assert::same($events, ['child finished', 'caller joined']);
    }

    public function completedChildReleasesItsParent(): void
    {
        $parent = task(static fn() => task(static fn() => 42));
        $reference = \WeakReference::create($parent);
        $child = $parent->await();
        unset($parent);

        Assert::same($reference->get(), null);
        Assert::same($child->await(), 42);
    }

    public function completedHandleReleasesTheTaskBody(): void
    {
        $target = new \ArrayIterator([]);
        $reference = \WeakReference::create($target);
        $handle = task(static fn() => $target->count());
        unset($target);

        Assert::same($handle->await(), 0);
        Assert::same($reference->get(), null);
    }

    public function taskHandlesCannotBeCloned(): void
    {
        $handle = task(static fn() => null);
        $handle->await();

        Assert::false(new \ReflectionClass($handle)->isCloneable());
    }

    public function callerCanRecoverFromAFailureInANestedGroup(): void
    {
        $failure = new \DomainException();
        $result = task(static function () use ($failure) {
            try {
                task(static fn(Group $nested) => $nested->task(static fn() => throw $failure))->await();
            } catch (\DomainException $caught) {
                return $caught;
            }

            return null;
        })->await();

        Assert::same($result, $failure);
    }

    public function parentCanRecoverAfterAGroupTaskHasAlreadyFailed(): void
    {
        $failure = new \DomainException();
        $result = task(static function (Group $group) use ($failure) {
            $child = $group->task(static fn() => throw $failure);
            delay(ZERO);

            try {
                return $child->await();
            } catch (\DomainException $caught) {
                return $caught;
            }
        })->await();

        Assert::same($result, $failure);
    }

    public function siblingAwaitLeavesFailureForTheParent(): void
    {
        $failure = new \DomainException();

        try {
            task(static function () use ($failure) {
                $child = task(static fn() => throw $failure);
                task(static function () use ($child) {
                    try {
                        $child->await();
                    } catch (\DomainException) {
                    }
                });
            })->await();
        } catch (\DomainException $caught) {
            Assert::same($caught, $failure);

            return;
        }

        Assert::fail('The parent must report the child failure.');
    }
}
