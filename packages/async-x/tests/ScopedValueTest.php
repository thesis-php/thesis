<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\AsyncX\Tests\thrown;

#[Test]
final class ScopedValueTest
{
    public function tasksCaptureBindingsAtCreation(): void
    {
        /** @var ScopedValue<?string> */
        $value = new ScopedValue('default');

        $value->with('outer', static fn() => async(static function (Group $group) use ($value) {
            $child = $value->with(null, static fn() => $group->task(static function () use ($value) {
                Assert::true($value->isset());

                return $value->get();
            }));
            $daemon = $group->daemon($value->get(...));

            Assert::null($child->await());
            Assert::same($daemon->await(), 'outer');
            Assert::same($value->get(), 'outer');
        }));

        Assert::false($value->isset());
        Assert::same($value->get(), 'default');
    }

    public function restoresBindingAfterFailure(): void
    {
        /** @var ScopedValue<string> */
        $value = new ScopedValue('default');
        $failure = new \RuntimeException();

        $result = $value->with('outer', static fn() => [
            $value->isset(),
            thrown(static fn() => $value->with('inner', static fn() => throw $failure)),
            $value->get(),
        ]);

        Assert::same($result, [true, $failure, 'outer']);
    }

    public function releasingInheritedValuePreservesBodyFailure(): void
    {
        /** @var ScopedValue<object> */
        $value = new ScopedValue();
        $body = new \RuntimeException('body');
        $cleanup = new \RuntimeException('cleanup');

        $failure = async(static function (Group $group) use ($value, $body, $cleanup) {
            $object = new readonly class ($cleanup) {
                public function __construct(
                    private \Throwable $error,
                ) {}

                public function __destruct()
                {
                    throw $this->error;
                }
            };

            $task = $value->with($object, static fn() => $group->task(static fn() => throw $body));
            unset($object);

            return thrown($task->await(...));
        });

        Assert::true($failure === $body);
        Assert::same(suppressed($failure), [$cleanup]);
    }

    public function retainedVirtualRootReleasesInheritedValue(): void
    {
        /** @var ScopedValue<?\stdClass> */
        $value = new ScopedValue();
        $object = new \stdClass();
        $reference = \WeakReference::create($object);

        $fiber = $value->with($object, static fn() => virtualTime(static function () use ($value, $reference) {
            Assert::same($value->get(), $reference->get());

            return \Fiber::getCurrent() ?? throw new \LogicException();
        }));

        unset($object);
        Assert::true($fiber->isTerminated());
        Assert::null($reference->get());
    }

    public function forceClosedWorkerReleasesBindingsWhileTaskIsRetained(): void
    {
        /** @var ScopedValue<\stdClass> */
        $value = new ScopedValue();
        $reference = null;
        $task = null;
        $ended = false;

        $run = static function () use ($value, &$reference, &$task, &$ended) {
            async(static function (Group $group) use ($value, &$reference, &$task, &$ended) {
                $object = new \stdClass();
                $reference = \WeakReference::create($object);
                $task = $value->with($object, static function () use ($group, &$ended) {
                    return $group->task(static function () use (&$ended) {
                        try {
                            \Fiber::suspend();
                        } finally {
                            $ended = true;
                        }
                    });
                });
                unset($object);
                checkpoint();
            });
        };

        Assert::instanceOf(thrown(static fn() => virtualTime($run)), Deadlock::class);
        gc_collect_cycles();

        Assert::instanceOf($task, Task::class);
        Assert::true($ended);
        Assert::instanceOf($reference, \WeakReference::class);
        Assert::null($reference->get());
    }
}
