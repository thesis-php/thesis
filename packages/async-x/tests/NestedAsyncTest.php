<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use const Thesis\Time\ZERO;

#[Test]
final class NestedAsyncTest
{
    public function asyncReturnsTheBodyResultAfterTheChildrenFinish(): void
    {
        $events = [];
        $result = async(static function (Group $group) use (&$events) {
            $group->task(static function () use (&$events) {
                checkpoint();
                $events[] = 'child finished';
            });
            $events[] = 'body finished';

            return 42;
        });

        Assert::same($result, 42);
        Assert::same($events, ['body finished', 'child finished']);
    }

    public function spawnedTaskOwnsItsNestedGroupAfterSuspension(): void
    {
        $events = [];
        async(static function (Group $root) use (&$events) {
            $caller = $root->task(static function (Group $group) use (&$events) {
                delay(ZERO);

                $group->task(static function () use (&$events) {
                    delay(ZERO);
                    $events[] = 'child finished';
                });
            });

            $caller->await();
            $events[] = 'caller joined';
        });

        Assert::same($events, ['child finished', 'caller joined']);
    }

    public function completedChildReleasesItsParent(): void
    {
        async(static function (Group $scope) {
            $parent = $scope->task(static fn(Group $group) => $group->task(static fn() => 42));
            $reference = \WeakReference::create($parent);
            $child = $parent->await();
            unset($parent);

            Assert::same($reference->get(), null);
            Assert::same($child->await(), 42);
        });
    }

    public function completedHandleReleasesTheTaskBody(): void
    {
        async(static function (Group $scope) {
            $target = new \ArrayIterator([]);
            $reference = \WeakReference::create($target);
            $handle = $scope->task(static fn() => $target->count());
            unset($target);

            Assert::same($handle->await(), 0);
            Assert::same($reference->get(), null);
        });
    }

    public function taskHandlesCannotBeCloned(): void
    {
        async(static function (Group $scope) {
            $handle = $scope->task(static fn() => null);
            $handle->await();

            Assert::false(new \ReflectionClass($handle)->isCloneable());
        });
    }

    public function callerCanRecoverFromAFailureInANestedGroup(): void
    {
        $failure = new \DomainException();
        $result = async(static function () use ($failure) {
            try {
                async(static fn(Group $nested) => $nested->task(static fn() => throw $failure));
            } catch (\DomainException $caught) {
                return $caught;
            }

            return null;
        });

        Assert::same($result, $failure);
    }

    public function parentCanRecoverAfterAGroupTaskHasAlreadyFailed(): void
    {
        $failure = new \DomainException();
        $result = async(static function (Group $group) use ($failure) {
            $child = $group->task(static fn() => throw $failure);
            delay(ZERO);

            try {
                return $child->await();
            } catch (\DomainException $caught) {
                return $caught;
            }
        });

        Assert::same($result, $failure);
    }

    public function siblingAwaitLeavesFailureForTheParent(): void
    {
        $failure = new \DomainException();

        try {
            async(static function (Group $group) use ($failure) {
                $child = $group->task(static fn() => throw $failure);
                $group->task(static function () use ($child) {
                    try {
                        $child->await();
                    } catch (\DomainException) {
                    }
                });
            });
        } catch (\DomainException $caught) {
            Assert::same($caught, $failure);

            return;
        }

        Assert::fail('The parent must report the child failure.');
    }
}
