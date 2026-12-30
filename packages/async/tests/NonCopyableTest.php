<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;

#[Test]
final class NonCopyableTest
{
    public function rejectsCloningAndSerialization(): void
    {
        $handle = new NonCopyableHandle();
        $name = $handle::class;
        $payload = \sprintf('O:%d:"%s":0:{}', \strlen($name), $name);

        $clone = thrown(static fn() => clone $handle);
        Assert::instanceOf($clone, \BadMethodCallException::class);
        Assert::same($clone->getMessage(), "\"{$name}\" is not cloneable");

        foreach ([thrown(static fn() => serialize($handle)), thrown(static fn() => unserialize($payload))] as $error) {
            Assert::instanceOf($error, \BadMethodCallException::class);
            Assert::same($error->getMessage(), "\"{$name}\" is not serializable");
        }
    }
}

final class NonCopyableHandle
{
    use NonCopyable;
}
