<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Tests\socketPair;
use const Thesis\Async\Internal\LOOP;

#[Test]
final class StreamInterruptionTest
{
    public function onlyInterruptionWakesTheRemovedWait(): void
    {
        [$stream, $peer] = socketPair();

        try {
            $first = new Suspension();
            $firstId = LOOP->watchStream($stream, Event::Read, $first);
            Assert::true(LOOP->cancel($firstId));
            Assert::false($first->isDone);

            $second = new Suspension();
            $secondId = LOOP->watchStream($stream, Event::Read, $second);
            LOOP->interruptStream($firstId);
            Assert::false($first->isDone);
            Assert::false($second->isDone);

            $third = new Suspension();
            $thirdId = LOOP->watchStream($stream, Event::Read, $third);
            LOOP->interruptStream($secondId);
            Assert::true($second->isDone);
            Assert::false(LOOP->cancel($secondId));
            Assert::false($third->isDone);
            Assert::true(LOOP->cancel($thirdId));
            Assert::false($third->isDone);

            $last = new Suspension();
            $lastId = LOOP->watchStream($stream, Event::Read, $last);
            LOOP->interruptStream($lastId);
            Assert::true($last->isDone);
            Assert::false(LOOP->cancel($lastId));
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }
}
