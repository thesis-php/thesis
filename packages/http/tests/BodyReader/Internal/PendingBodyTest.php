<?php

declare(strict_types=1);

namespace Thesis\Http\BodyReader\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\BodyReader;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Io\StreamClosed;
use const Thesis\Http\EMPTY_BODY;

#[Test]
final class PendingBodyTest
{
    public function transfersEachKindOfSourceOnce(): void
    {
        $reader = new BodyReader\Bytes('abc');
        Assert::same(new PendingBody('')->take(), EMPTY_BODY);
        Assert::same(new PendingBody('abc')->take()->read(2), 'ab');
        Assert::same(new PendingBody($reader)->take(), $reader);
        $pending = new PendingBody(static fn() => $reader);
        Assert::same($pending->take(), $reader);
        Expect::exception(\LogicException::class)->withMessage('The message body has already been taken.');
        $pending->take();
    }

    public function releasesAnUnclaimedReaderWhenDiscarded(): void
    {
        $reader = new Chunks(['x']);
        $pending = new PendingBody($reader);
        unset($pending);
        Expect::exception(StreamClosed::class);
        $reader->read(1);
    }

    public function closingDoesNotInvokeTheFactory(): void
    {
        $pending = new PendingBody(static fn() => throw new \LogicException('Unexpected factory call.'));
        $pending->close();
        Expect::exception(\LogicException::class)->withMessage('The message body has already been taken.');
        $pending->take();
    }
}
