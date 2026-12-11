<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Internal\BodyInput;
use Thesis\Http\Server\Stub\TimedReader;
use Thesis\Io\Buffer;
use Thesis\Io\StringReader;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\now;
use function Thesis\Async\shield;
use function Thesis\Http\thrown;
use function Thesis\Net\socketPair;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
#[Covers(BodyInput::class)]
final class BodyInputTest
{
    #[VirtualTime]
    public function limitsEachWaitToTheSmallerOfIdleTimeoutAndRemainingRateCredit(): void
    {
        $start = now();
        $source = new TimedReader([[ms(700), 'a'], [sec(2), 'b']]);
        $input = new BodyInput(new Buffer(), $source, sec(2), 10, minBytesPerSecond: 10);
        Assert::same($input->read(1), 'a');
        Assert::instanceOf(thrown(static fn() => $input->read(1)), MalformedMessage::class);
        Assert::equals(now()->sub($start), ms(1100));

        $start = now();
        $source = new TimedReader([[sec(1), 'a']]);
        $input = new BodyInput(new Buffer(), $source, ms(200), 10, minBytesPerSecond: 10);
        Assert::instanceOf(thrown(static fn() => $input->read(1)), MalformedMessage::class);
        Assert::equals(now()->sub($start), ms(200));
    }

    public function selectsTheReaderFromTheMessageLength(): void
    {
        $input = new BodyInput(new Buffer(), new StringReader('abc'), sec(1), 10);
        Assert::null($input->decode(0));
        Assert::instanceOf($input->decode(null), ChunkedReader::class);
        $reader = $input->decode(3);
        Assert::instanceOf($reader, FixedLengthReader::class);
        Assert::same($reader->size, 3);
    }

    public function allowsTwoImmediateSocketReadsPerTick(): void
    {
        [$socket, $peer] = socketPair();
        $peer->write('abc');
        $input = new BodyInput(new Buffer(), $socket, sec(1), 10);
        $bytes = '';
        $done = new Deferred();
        $reading = new \Fiber(static function () use ($input, &$bytes, $done) {
            for ($i = 0; $i < 3; ++$i) {
                $bytes .= $input->read(1);
            }
            $done->complete(null);
        });
        $reading->start();
        $firstTick = $bytes;
        $done->await();
        Assert::same($firstTick, 'ab');
        Assert::same($bytes, 'abc');
        $socket->close();
        $peer->close();
    }

    public function cancelledProbeLeavesReadyBytesForAShieldedRead(): void
    {
        [$socket, $peer] = socketPair();
        $input = new BodyInput(new Buffer(), $socket, sec(1), 1);
        $peer->write('x');
        $peer->closeWrite();

        try {
            async(static function (Group $group) use ($input) {
                $task = $group->task(static function () use ($group, $input) {
                    $group->cancelChildren();
                    Assert::instanceOf(thrown(static fn() => $input->read(1)), Cancelled::class);

                    shield(static function () use ($input) {
                        Assert::same($input->read(1), 'x');
                        Assert::null($input->read(1));
                    });
                });

                Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
            });
        } finally {
            $socket->close();
            $peer->close();
        }
    }
}
