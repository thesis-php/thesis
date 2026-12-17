<?php

declare(strict_types=1);

namespace Thesis;

use Testo\Assert;
use Testo\Test;

#[Test]
final class SuppressedTest
{
    public function anErrorStartsWithNoSuppressedFailures(): void
    {
        Assert::same(Suppressed::all(new \Error()), []);
    }

    public function keepsDistinctObjectsInOrderOfFirstAddition(): void
    {
        $cause = new \Exception();
        $error = new \RuntimeException(previous: $cause);
        $first = new \Error('Cleanup failed.');
        $second = new \Error('Cleanup failed.');

        Suppressed::add($error, $first);
        Suppressed::add($error, $second);
        Suppressed::add($error, $first);
        Suppressed::add($error, $error);

        Assert::same(Suppressed::all($error), [$first, $second]);
        Assert::same($error->getPrevious(), $cause);
        Assert::same(Suppressed::all($cause), []);
    }

    public function combineKeepsTheFirstFailureAndAttachesTheRestInOrder(): void
    {
        $first = new \RuntimeException();
        $second = new \Error();
        $third = new \LogicException();

        $failure = Suppressed::combine(null, $first);
        Assert::same($failure, $first);
        Assert::same(Suppressed::all($failure), []);

        $failure = Suppressed::combine($failure, $second);
        $failure = Suppressed::combine($failure, $third);

        Assert::same($failure, $first);
        Assert::same(Suppressed::all($failure), [$second, $third]);
    }

    public function returnsOnlyDirectFailuresEvenInACycle(): void
    {
        $outer = new \Error();
        $inner = new \Exception();
        $cleanup = new \RuntimeException();

        Suppressed::add($outer, $inner);
        Suppressed::add($inner, $outer);
        Suppressed::add($inner, $cleanup);

        Assert::same(Suppressed::all($outer), [$inner]);
        Assert::same(Suppressed::all($inner), [$outer, $cleanup]);
        Assert::same(Suppressed::all($cleanup), []);
    }

    public function keepsTheSuppressedFailureOnlyWhileTheErrorIsAlive(): void
    {
        $error = new \Exception();
        $cleanup = new \Error();
        $reference = \WeakReference::create($cleanup);
        Suppressed::add($error, $cleanup);
        unset($cleanup);

        Assert::instanceOf($reference->get(), \Error::class);
        Assert::same(Suppressed::all($error), [$reference->get()]);
        unset($error);
        Assert::null($reference->get());
    }

    public function theCollectorCanReleaseMutuallySuppressedErrors(): void
    {
        $first = new \Exception();
        $second = new \Exception();
        $reference = \WeakReference::create($first);
        Suppressed::add($first, $second);
        Suppressed::add($second, $first);
        unset($first, $second);

        gc_collect_cycles();

        Assert::true($reference->get() === null);
    }
}
