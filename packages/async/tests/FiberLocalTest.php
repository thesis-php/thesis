<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;

#[Test]
final class FiberLocalTest
{
    public function aCopyKeepsTheDefaultAndStartsWithoutBindings(): void
    {
        $value = new FiberLocal('default');
        $value->with('bound', static function () use ($value) {
            $copy = clone $value;
            Assert::false($copy->isset());
            Assert::same($copy->get(), 'default');
            Assert::same($copy->with('other', $value->get(...)), 'bound');
        });
    }

    public function boundNullIsNotReplacedByDefault(): void
    {
        /** @var FiberLocal<?string> */
        $value = new FiberLocal('default');

        $inTask = static fn() => async(static fn(Group $group) => $group->task($value->get(...))->await());

        $observed = $value->with('outer', static fn() => [
            $value->with(null, $value->get(...)),
            $value->with(null, $inTask),
        ]);

        Assert::same($observed, [null, 'default']);
    }

    public function isBoundTellsBindingFromAbsenceWhateverTheValue(): void
    {
        /** @var FiberLocal<?string> */
        $value = new FiberLocal('default');
        /** @var FiberLocal<?string> */
        $other = new FiberLocal();

        $observed = [
            $value->isset(),
            $value->with('bound', $value->isset(...)),
            $value->with(null, $value->isset(...)),
            $value->with('default', $value->isset(...)),
            $other->with('other', $value->isset(...)),
            $value->with(
                value: 'bound',
                fn: static fn() => async(static fn(Group $group) => $group->task($value->isset(...))->await()),
            ),
            $value->isset(),
        ];

        Assert::same($observed, [false, true, true, true, false, false, false]);
    }

    public function previousValueIsRestoredWhenFnFails(): void
    {
        /** @var FiberLocal<?string> */
        $value = new FiberLocal();
        $failure = new \RuntimeException('failed');

        $observed = $value->with('outer', static fn() => [
            thrown(static fn() => $value->with('inner', static fn() => throw $failure)),
            $value->get(),
        ]);

        Assert::same($observed, [$failure, 'outer']);
        Assert::null($value->get());
    }

    public function preservesAnObjectAcrossANullBinding(): void
    {
        $object = new \stdClass();
        /** @var FiberLocal<?\stdClass> */
        $value = new FiberLocal();

        $observed = $value->with($object, static fn() => [
            $value->with(null, $value->get(...)),
            $value->get(),
        ]);

        Assert::same($observed, [null, $object]);
    }

    public function childTaskStartsUnbound(): void
    {
        /** @var FiberLocal<?string> */
        $value = new FiberLocal();

        $observed = async(static function (Group $group) use ($value) {
            $inside = $value->with('spawn', static fn() => $group->task($value->get(...)));
            $outside = $group->task($value->get(...));

            return [$inside->await(), $outside->await()];
        });

        Assert::same($observed, [null, null]);
    }

    public function everyFiberHasItsOwnValue(): void
    {
        /** @var FiberLocal<?string> */
        $value = new FiberLocal();
        $observed = [];

        $value->with('main', static function () use ($value, &$observed) {
            $fibers = [];

            foreach (['a', 'b'] as $name) {
                $fiber = new \Fiber(static function () use ($value, &$observed, $name) {
                    $observed[$name . ' before'] = $value->get();
                    $value->with($name, static function () use ($value, &$observed, $name) {
                        \Fiber::suspend();
                        $observed[$name . ' after'] = $value->get();
                    });
                    $observed[$name . ' unbound'] = $value->get();
                });
                $fiber->start();
                $fibers[] = $fiber;
            }

            foreach ($fibers as $fiber) {
                $fiber->resume();
            }

            $observed['main'] = $value->get();
        });

        Assert::same($observed, [
            'a before' => null,
            'b before' => null,
            'a after' => 'a',
            'a unbound' => null,
            'b after' => 'b',
            'b unbound' => null,
            'main' => 'main',
        ]);
    }

    public function valueGoesAwayWithFiber(): void
    {
        /** @var FiberLocal<?\stdClass> */
        $value = new FiberLocal();
        $object = new \stdClass();
        $reference = \WeakReference::create($object);
        $fiber = new \Fiber(static function () use ($value, $object) {
            $value->with($object, static fn() => \Fiber::suspend());
        });
        $fiber->start();
        unset($object);

        Assert::notNull($reference->get());

        unset($fiber);

        Assert::null($reference->get());
    }
}
