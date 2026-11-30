<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;

#[Test]
final class SuppressedTest
{
    public function bodyFailureKeepsUnhandledChildrenAndTheirFailures(): void
    {
        $body = new \DomainException();
        $child = new \RuntimeException();
        $grandchild = new \LogicException();
        $handled = new \OverflowException();

        try {
            async(static function (Group $group) use ($body, $child, $grandchild, $handled) {
                $group->task(static function (Group $group) use ($child, $grandchild) {
                    $group->task(static fn() => throw $grandchild);

                    throw $child;
                });

                try {
                    $group->task(static fn() => throw $handled)->await();
                } catch (\OverflowException) {
                }

                $group->task(static fn() => throw $child);

                throw $body;
            });
        } catch (\DomainException $caught) {
            Assert::same($caught, $body);
            Assert::same(suppressed($caught), [$child]);
            Assert::same(suppressed($child), [$grandchild]);
            Assert::same(suppressed($grandchild), []);
        }
    }

    public function successfulBodyReportsChildrenInCompletionOrder(): void
    {
        $first = new \DomainException();
        $second = new \RuntimeException();
        $third = new \LogicException();

        try {
            async(static function (Group $group) use ($first, $second, $third) {
                $one = $group->task(static fn() => throw $first);
                $two = $group->task(static function () use ($one, $second) {
                    try {
                        $one->await();
                    } catch (\DomainException) {
                        throw $second;
                    }
                });
                $group->task(static function () use ($two, $third) {
                    try {
                        $two->await();
                    } catch (\RuntimeException) {
                        throw $third;
                    }
                });
            });
        } catch (\DomainException $caught) {
            Assert::same($caught, $first);
            Assert::same(suppressed($caught), [$second, $third]);

            return;
        }

        Assert::fail('Expected the first child failure.');
    }

    public function nestedTasksKeepBothDirectLinksBetweenSharedErrors(): void
    {
        $outer = new \DomainException();
        $inner = new \RuntimeException();

        try {
            async(static function (Group $group) use ($outer, $inner) {
                $group->task(static function (Group $group) use ($outer, $inner) {
                    $group->task(static fn() => throw $outer);

                    throw $inner;
                });

                throw $outer;
            });
        } catch (\DomainException $caught) {
            Assert::same(suppressed($caught), [$inner]);
            Assert::true(suppressed($inner) === [$outer]);
        }
    }
}
