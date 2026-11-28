<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\TaskNode;
use const Thesis\Time\ZERO;

#[Test]
final class NestedAsyncTest
{
    public function spawnedTaskOwnsItsNestedGroupAfterSuspension(): void
    {
        task(static function (Group $root) {
            $caller = $root->task(static function () {
                delay(ZERO);

                return task(static fn(Group $nested) => $nested)->await();
            });

            $nested = $caller->await();
            Assert::true(new \ReflectionProperty(TaskNode::class, 'parent')->getValue($nested) === $caller);
        })->await();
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
