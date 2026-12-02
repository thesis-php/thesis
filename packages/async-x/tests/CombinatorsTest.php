<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class CombinatorsTest
{
    public function combinatorsTreatAnotherTasksCancellationAsAnInputFailure(): void
    {
        $error = thrown(static fn() => timeout(\Thesis\Time\ZERO_DURATION, static fn() => null))->getPrevious();
        \assert($error instanceof Cancelled);
        $tasks = [static fn() => throw $error, static fn() => 42];

        Assert::same(allSettled($tasks), [[1 => 42], [0 => $error]]);
        Assert::same(race($tasks), 42);
    }

    public function preservesKeysAndCollectsThrowableValues(): void
    {
        $error = new \DomainException();
        $tasks = [
            7 => static function () use ($error) {
                checkpoint();

                return $error;
            },
            'null' => static fn() => null,
        ];

        Assert::same(all($tasks), [7 => $error, 'null' => null]);
        $tasks['failed'] = static fn() => throw $error;
        Assert::same(allSettled($tasks), [[7 => $error, 'null' => null], ['failed' => $error]]);
    }

    public function joinsLosersBeforeReturningOrThrowing(): void
    {
        virtualTime(static function () {
            $error = new \DomainException();
            $cleaned = 0;
            $slow = static function () use (&$cleaned) {
                try {
                    delay(sec(10));
                    Assert::fail('Expected cancellation.');
                } finally {
                    shield(checkpoint(...));
                    ++$cleaned;
                }
            };
            $fail = static function () use ($error) {
                delay(ms(1));

                throw $error;
            };
            Assert::same(thrown(static fn() => all([$slow, $fail])), $error);
            Assert::same($cleaned, 1);
            Assert::null(race([$slow, $fail, static function () {
                delay(ms(2));

                return null;
            }]));
            Assert::same($cleaned, 2);
        });
    }

    public function rethrowsFirstRaceFailureInCompletionOrder(): void
    {
        $early = new \DomainException();
        $late = new \RuntimeException();
        $caught = thrown(static fn() => race([
            static function () use ($late) {
                checkpoint();

                throw $late;
            },
            static fn() => throw $early,
        ]));

        Assert::same($caught, $early);
        Assert::same(suppressed($caught), [$late]);
    }

    public function acceptsAwaitAsACallable(): void
    {
        async(static function (Group $group) {
            $value = $group->task(static fn() => 42);
            $inputs = ['task' => $value->await(...), 'call' => static fn() => null];
            Assert::same(all($inputs), ['task' => 42, 'call' => null]);
            Assert::same(allSettled($inputs), [['task' => 42, 'call' => null], []]);
            Assert::same(race([$value->await(...)]), 42);
            Assert::same(all([static fn() => $value]), [$value]);
        });
    }

    public function losingAWaitLeavesTheOriginalTaskRunning(): void
    {
        virtualTime(static fn() => async(static function (Group $group) {
            $slow = $group->task(static function () {
                delay(sec(1));

                return 42;
            });

            Assert::same(race([$slow->await(...), static fn() => 7]), 7);
            Assert::same($slow->await(), 42);
        }));
    }

    public function handlesEmptyInput(): void
    {
        /** @var list<callable(): int> $tasks */
        $tasks = [];
        Assert::same(all($tasks), []);
        Assert::same(allSettled($tasks), [[], []]);
        Expect::exception(\ValueError::class);
        race($tasks);
    }
}
