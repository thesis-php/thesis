<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;

#[Test]
final class SuppressedTest
{
    public function handlingOneFailureLeavesTheOthersInCompletionOrder(): void
    {
        $first = new \DomainException();
        $handled = new \RuntimeException();
        $last = new \LogicException();

        $body = static function (Group $group) use ($first, $handled, $last) {
            $fail = static function (\Throwable $error) {
                shield(checkpoint(...));

                throw $error;
            };
            $group->task(static fn() => $fail($first));
            $child = $group->task(static fn() => $fail($handled));
            $sibling = \WeakReference::create($group->task(static fn() => $fail($last)));
            Assert::same(thrown(static fn() => shield($child->await(...))), $handled);
            // The first child can still be in the cancellation's stack trace.
            Assert::true($sibling->get() === null);
        };

        Assert::true(thrown(static fn() => async($body)) === $first);
        Assert::same(suppressed($first), [$last]);
    }

    public function bodyFailureKeepsUnhandledChildrenAndTheirFailures(): void
    {
        $body = new \DomainException();
        $child = new \RuntimeException();
        $grandchild = new \LogicException();
        $handled = new \OverflowException();

        $run = static function (Group $group) use ($body, $child, $grandchild, $handled) {
            try {
                $group->task(static fn() => throw $handled)->await();
            } catch (\OverflowException) {
            }

            $group->task(static function (Group $group) use ($child, $grandchild) {
                $group->task(static fn() => throw $grandchild);

                try {
                    checkpoint();
                } finally {
                    throw $child;
                }
            });

            throw $body;
        };

        $caught = thrown(static fn() => async($run));
        Assert::same($caught, $body);
        Assert::same(suppressed($caught), [$child]);
        Assert::same(suppressed($child), [$grandchild]);
        Assert::same(suppressed($grandchild), []);
    }

    public function successfulBodyReportsChildrenInCompletionOrder(): void
    {
        $first = new \DomainException();
        $second = new \RuntimeException();
        $third = new \LogicException();

        $caught = thrown(static fn() => async(static function (Group $group) use ($first, $second, $third) {
            $one = $group->task(static function () use ($first) {
                checkpoint();

                throw $first;
            });
            $two = $group->task(static function () use ($one, $second) {
                try {
                    shield($one->await(...));
                } catch (\DomainException) {
                    throw $second;
                }
            });
            $group->task(static function () use ($two, $third) {
                try {
                    shield($two->await(...));
                } catch (\RuntimeException) {
                    throw $third;
                }
            });
        }));

        Assert::same($caught, $first);
        Assert::same(suppressed($caught), [$second, $third]);
    }

    public function nestedTasksKeepBothDirectLinksBetweenSharedErrors(): void
    {
        $outer = new \DomainException();
        $inner = new \RuntimeException();

        $caught = thrown(static fn() => async(static function (Group $group) use ($outer, $inner) {
            $group->task(static function (Group $group) use ($outer, $inner) {
                $group->task(static fn() => throw $outer);

                try {
                    checkpoint();
                } finally {
                    throw $inner;
                }
            });

            throw $outer;
        }));

        Assert::same($caught, $outer);
        Assert::same(suppressed($caught), [$inner]);
        Assert::same(suppressed($inner), [$outer]);
    }
}
