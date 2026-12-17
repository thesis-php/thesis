<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use Thesis\Suppressed;
use function Thesis\Async\Tests\thrown;

#[Test]
final class SuppressedTest
{
    public function awaitingOneFailureKeepsAllFailuresInCompletionOrder(): void
    {
        $first = new \DomainException();
        $awaited = new \RuntimeException();
        $last = new \LogicException();

        $body = static function (Group $group) use ($first, $awaited, $last) {
            $fail = static function (\Throwable $error) {
                shield(checkpoint(...));

                throw $error;
            };
            $group->task(static fn() => $fail($first));
            $child = $group->task(static fn() => $fail($awaited));
            $sibling = \WeakReference::create($group->task(static fn() => $fail($last)));
            Assert::same(thrown(static fn() => shield($child->await(...))), $awaited);
            // The first child can still be in the cancellation's stack trace.
            Assert::true($sibling->get() === null);
        };

        Assert::true(thrown(static fn() => async($body)) === $first);
        Assert::same(Suppressed::all($first), [$awaited, $last]);
    }

    public function cancelledCallerKeepsTheNestedFailureInCompletionOrder(): void
    {
        $first = new \DomainException();
        $second = new \RuntimeException();
        $run = static function (Group $group) use ($first, $second) {
            $group->task(static function () use ($second) {
                checkpoint();

                throw $second;
            });

            Assert::instanceOf(thrown(static fn() => async(static fn() => throw $first)), Cancelled::class);
        };

        Assert::true(thrown(static fn() => async($run)) === $first);
        Assert::same(Suppressed::all($first), [$second]);
    }

    public function bodyFailureKeepsUnhandledChildrenAndTheirFailures(): void
    {
        $body = new \DomainException();
        $child = new \RuntimeException();
        $grandchild = new \LogicException();
        $handled = new \OverflowException();

        $run = static function (Group $group) use ($body, $child, $grandchild, $handled) {
            try {
                async(static fn() => throw $handled);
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

            try {
                new Deferred()->await();
            } finally {
                throw $body;
            }
        };

        $caught = thrown(static fn() => async($run));
        Assert::same($caught, $body);
        Assert::same(Suppressed::all($caught), [$child]);
        Assert::same(Suppressed::all($child), [$grandchild]);
        Assert::same(Suppressed::all($grandchild), []);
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
        Assert::same(Suppressed::all($caught), [$second, $third]);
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

            try {
                new Deferred()->await();
            } finally {
                throw $outer;
            }
        }));

        Assert::same($caught, $outer);
        Assert::same(Suppressed::all($caught), [$inner]);
        Assert::same(Suppressed::all($inner), [$outer]);
    }
}
