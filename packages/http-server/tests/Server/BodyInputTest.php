<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Internal\BodyInput;
use Thesis\Http\Server\Stub\CallbackReader;
use Thesis\Http\Server\Stub\TimedReader;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\StringReader;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\block;
use function Thesis\Async\now;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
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

    #[VirtualTime]
    public function chargesTheTimeSpentOnACancelledRead(): void
    {
        $source = new TimedReader([[ms(700), 'x']]);
        $input = new BodyInput(new Buffer(), $source, sec(2), 10, minBytesPerSecond: 10);
        $start = now();

        Assert::instanceOf(thrown(static fn() => timeout(ms(400), static fn() => $input->read(1))), TimedOut::class);
        $error = thrown(static fn() => $input->read(1));

        Assert::instanceOf($error, MalformedMessage::class);
        Assert::same($error->status, Status::REQUEST_TIMEOUT);
        Assert::equals(now()->sub($start), sec(1));
    }

    #[VirtualTime]
    public function rejectsBytesThatArriveWhenTheRateAllowanceIsExhausted(): void
    {
        $source = new CallbackReader(static function () {
            block(sec(1));

            return 'x';
        });
        $input = new BodyInput(new Buffer(), $source, sec(2), 10, minBytesPerSecond: 10);

        Expect::exception(MalformedMessage::class)->withMessage('The request body did not arrive in time.');
        $input->read(1);
    }

    public function zeroIdleTimeoutUsesTheCancellableRead(): void
    {
        [$socket, $peer] = socketPair();
        $peer->write('x');
        $input = new BodyInput(new Buffer(), $socket, sec(0), 1);
        $done = new Deferred();
        $reading = new \Fiber(static fn() => $done->complete($input->read(1)));

        try {
            $reading->start();
            $suspended = $reading->isSuspended();
            $bytes = $done->await();

            Assert::true($suspended);
            Assert::same($bytes, 'x');
        } finally {
            $socket->close();
            $peer->close();
        }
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

        $remaining = null;

        try {
            async(static function (Group $group) use ($input, &$remaining) {
                $task = $group->task(static function () use ($group, $input, &$remaining) {
                    $group->cancelChildren();

                    try {
                        $input->read(1);
                    } finally {
                        $remaining = shield(static fn() => $input->read(1));
                    }
                });

                Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
            });
            Assert::same($remaining, 'x');
        } finally {
            $socket->close();
            $peer->close();
        }
    }
}
