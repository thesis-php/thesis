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
            task(static function () use ($body, $child, $grandchild, $handled) {
                task(static function () use ($child, $grandchild) {
                    task(static fn() => throw $grandchild);

                    throw $child;
                });

                try {
                    task(static fn() => throw $handled)->await();
                } catch (\OverflowException) {
                }

                task(static fn() => throw $child);

                throw $body;
            })->await();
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
            task(static function () use ($first, $second, $third) {
                $one = task(static fn() => throw $first);
                $two = task(static function () use ($one, $second) {
                    try {
                        $one->await();
                    } catch (\DomainException) {
                        throw $second;
                    }
                });
                task(static function () use ($two, $third) {
                    try {
                        $two->await();
                    } catch (\RuntimeException) {
                        throw $third;
                    }
                });
            })->await();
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
            task(static function () use ($outer, $inner) {
                task(static function () use ($outer, $inner) {
                    task(static fn() => throw $outer);

                    throw $inner;
                });

                throw $outer;
            })->await();
        } catch (\DomainException $caught) {
            Assert::same(suppressed($caught), [$inner]);
            Assert::true(suppressed($inner) === [$outer]);
        }
    }
}
