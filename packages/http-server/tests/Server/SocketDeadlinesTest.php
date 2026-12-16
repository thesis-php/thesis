<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Dispatcher;
use Thesis\Http\Server\Internal\SocketDeadlines;
use Thesis\Io\Buffer;
use Thesis\Io\WriteFailed;
use Thesis\Net\Socket;
use Thesis\Net\SocketClosed;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\block;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\observe;
use function Thesis\Async\timeoutOr;
use function Thesis\Http\thrown;
use function Thesis\Time\sec;

#[Test]
#[VirtualTime, RandomizeSchedule]
#[Covers(SocketDeadlines::class)]
final class SocketDeadlinesTest
{
    public function keepingDeadlinesDoesNotKeepTheFinishedGroupAlive(): void
    {
        [$deadlines, $owner] = async(static fn(Group $group) => [
            new SocketDeadlines($group, sec(3)),
            \WeakReference::create($group),
        ]);

        gc_collect_cycles();
        Assert::null($owner->get());
        unset($deadlines);
    }

    public function aContendedIdleReadReturnsNullAtImmediateEof(): void
    {
        async(static function (Group $group) {
            $idle = new SocketDeadlines($group, sec(3));
            [$first, $peer] = Socket::pair();
            [$second, $other] = Socket::pair();
            $pending = $group->task(static fn() => $idle->read($first, 1));
            delay(sec(1));
            $other->closeWrite();

            Assert::null($idle->read($second, 1));
            Assert::false($second->isClosed);
            Assert::false($pending->isDone);
            $peer->write('a');
            Assert::same($pending->await(), 'a');
        });
    }

    public function runsOneTimerOnlyWhileOperationsWait(): void
    {
        $timers = 0;
        $onTask = static function (TaskCreated $event) use (&$timers) {
            if ($event->label === 'HTTP socket deadlines') {
                ++$timers;
            }
        };
        $run = static function () use (&$timers) {
            async(static function (Group $group) use (&$timers) {
                $deadlines = new SocketDeadlines($group, sec(3));
                [$first, $firstPeer] = Socket::pair();
                [$second, $secondPeer] = Socket::pair();

                try {
                    $deadlines->write($first, 'x');
                    Assert::same($firstPeer->read(1), 'x');
                    Assert::same($timers, 0);

                    $reading = $group->task(static fn() => $deadlines->read($first, 1));
                    delay(sec(1));

                    Assert::null($deadlines->read($second, 1));
                    Assert::null($reading->await());
                } finally {
                    $firstPeer->close();
                    $secondPeer->close();
                }
            });
        };

        observe(new Dispatcher([$onTask]), $run);

        Assert::same($timers, 1);
    }

    public function anUncontendedReadStartsItsDeadlineAfterYielding(): void
    {
        async(static function (Group $group) {
            $idle = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            /** @var Deferred<?non-empty-string> */
            $done = new Deferred();
            $reading = new \Fiber(static fn() => $done->complete($idle->read($socket, 1)));
            $start = now();

            $reading->start();
            block(sec(1));

            Assert::null($done->await());
            Assert::equals(now()->sub($start), sec(4));
            $peer->close();
        });
    }

    public function aContendedReadYieldsBeforeTakingAvailableBytes(): void
    {
        async(static function (Group $group) {
            $idle = new SocketDeadlines($group, sec(3));
            [$waiting, $other] = Socket::pair();
            [$socket, $peer] = Socket::pair();
            $first = $group->task(static fn() => $idle->read($waiting, 1));
            delay(sec(1));
            $peer->write('a');

            /** @var Deferred<?non-empty-string> */
            $done = new Deferred();
            $reading = new \Fiber(static fn() => $done->complete($idle->read($socket, 1)));
            $reading->start();
            Assert::false($done->isDone);

            Assert::same($done->await(), 'a');
            Assert::null($first->await());
            $other->close();
            $socket->close();
            $peer->close();
        });
    }

    public function closingAReadingSocketPropagatesTheOwnersClose(): void
    {
        async(static function (Group $group) {
            $operations = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            $read = $group->task(static fn() => thrown(static fn() => $operations->read($socket, 1)));
            delay(sec(1));
            $socket->close();
            Assert::instanceOf($read->await(), SocketClosed::class);
            $peer->close();
        });
    }

    public function aPartialWriteSendsOnlyTheRemainingBytesAndClearsItsDeadline(): void
    {
        async(static function (Group $group) {
            $operations = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            $payload = str_repeat('0123456789abcdef', 131_072);
            $write = $group->task(static function () use ($operations, $socket, $payload) {
                $operations->write($socket, $payload);
                $socket->closeWrite();
            });
            delay(sec(1));
            Assert::false($write->isDone);
            $received = '';

            while (($bytes = $peer->read(65_536)) !== null) {
                $received .= $bytes;
            }
            $write->await();
            Assert::same($received, $payload);
            delay(sec(3));
            Assert::false($socket->isClosed);
            $socket->close();
            $peer->close();
        });
    }

    public function readingAgainMovesTheSocketBehindOlderWaits(): void
    {
        async(static function (Group $group) {
            $idle = new SocketDeadlines($group, sec(3));
            [$first, $peer] = Socket::pair();
            [$second, $other] = Socket::pair();
            $start = now();
            $read = $group->task(static fn() => $idle->read($first, 1));
            delay(sec(1));
            $older = $group->task(static fn() => $idle->read($second, 1));
            delay(sec(1));
            $peer->write('a');
            Assert::same('a', $read->await());
            $newer = $group->task(static fn() => $idle->read($first, 1));

            Assert::null($older->await());
            Assert::equals(sec(4), now()->sub($start));
            Assert::false($newer->isDone);
            Assert::null($newer->await());
            Assert::equals(sec(5), now()->sub($start));
            Assert::true($first->isClosed);
            Assert::true($second->isClosed);
            $peer->close();
            $other->close();
        });
    }

    public function aFinishedReadCanStayOutOfTheQueuePastItsOldDeadline(): void
    {
        async(static function (Group $group) {
            $idle = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            $read = $group->task(static fn() => $idle->read($socket, 1));
            delay(sec(1));
            $peer->write('a');
            Assert::same('a', $read->await());
            delay(sec(4));
            Assert::false($socket->isClosed);

            $start = now();
            Assert::null($idle->read($socket, 1));
            Assert::equals(sec(3), now()->sub($start));
            $peer->close();
        });
    }

    public function waitingForAnotherWriterCountsAgainstTheDeadline(): void
    {
        async(static function (Group $group) {
            $writes = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            $owner = $group->task(static function () use ($socket) {
                try {
                    $socket->write(str_repeat('x', 8 * 1024 * 1024));
                } catch (SocketClosed) {
                    return true;
                }

                return false;
            });
            delay(sec(1));
            $start = now();

            $queued = $group->task(static function () use ($socket, $writes) {
                try {
                    $writes->write($socket, 'b');
                } catch (WriteFailed $error) {
                    return $error->getMessage();
                }

                return null;
            });
            Assert::same('The response write did not complete in time.', $queued->await());

            Assert::equals(sec(3), now()->sub($start));
            Assert::true($owner->await());
            $peer->close();
        });
    }

    public function reportsASocketErrorAfterAnImmediatePartialWrite(): void
    {
        async(static function (Group $group) {
            $writes = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            $payload = str_repeat('x', 2 * 1024 * 1024);
            $write = $group->task(static fn() => thrown(static fn() => $writes->write($socket, $payload)));
            delay(sec(1));
            Assert::false($write->isDone);
            $peer->close();

            Assert::instanceOf($write->await(), WriteFailed::class);
            Assert::true($socket->isClosed);
        });
    }

    public function startsANewTimerAfterCancellation(): void
    {
        async(static function (Group $group) {
            $idle = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            $reading = $group->task(static fn() => $idle->read($socket, 1));
            delay(sec(1));
            $group->cancelChildren();
            Assert::instanceOf(thrown($reading->await(...)), TaskCancelled::class);
            $start = now();

            $result = timeoutOr(sec(5), static fn() => $idle->read($socket, 1), 'No socket deadline fired.');

            Assert::null($result);
            Assert::equals(now()->sub($start), sec(3));
            $peer->close();
        });
    }

    public function cancellingAfterAnImmediatePartialWriteClosesTheSocket(): void
    {
        async(static function (Group $group) {
            $writes = new SocketDeadlines($group, sec(3));
            [$socket, $peer] = Socket::pair();
            timeoutOr(sec(1), static fn() => $writes->write($socket, str_repeat('x', 8 * 1024 * 1024)));

            Assert::true($socket->isClosed);
            Assert::same($peer->read(1), 'x');
        });
    }

    public function cancellingAQueuedWriteKeepsTheCurrentWriterAndItsSocketAlive(): void
    {
        async(static function (Group $group) {
            $writes = new SocketDeadlines($group, sec(5));
            [$socket, $peer] = Socket::pair();
            $payload = str_repeat('x', 2 * 1024 * 1024);
            $owner = $group->task(static fn() => $socket->write($payload));
            delay(sec(1));
            Assert::false($owner->isDone);
            $queued = $group->task(static fn() => $writes->write($socket, 'discard'));
            delay(sec(1));
            $queued->cancel();
            Assert::instanceOf(thrown($queued->await(...)), TaskCancelled::class);
            Assert::false($socket->isClosed);

            $buffer = new Buffer();
            $buffer->fill($peer, \strlen($payload));
            Assert::same($buffer->drain(), $payload);
            $owner->await();
            delay(sec(5));
            $writes->write($socket, 'ok');
            Assert::same($peer->read(2), 'ok');
            $socket->close();
            $peer->close();
        });
    }

    public function aQueuedWriteDoesNotExtendTheFirstDeadline(): void
    {
        async(static function (Group $group) {
            $writes = new SocketDeadlines($group, sec(3));
            [$slow, $peer] = Socket::pair();
            [$fast, $receiver] = Socket::pair();
            $start = now();
            $first = $group->task(static function () use ($writes, $slow) {
                try {
                    $writes->write($slow, str_repeat('x', 8 * 1024 * 1024));
                } catch (WriteFailed $error) {
                    return $error->getMessage();
                }

                return null;
            });
            delay(sec(1));
            $second = $group->task(static function () use ($writes, $slow) {
                try {
                    $writes->write($slow, 'b');
                } catch (SocketClosed) {
                    return true;
                }

                return false;
            });
            $writes->write($fast, 'ok');
            Assert::same('ok', $receiver->read(2));
            Assert::same('The response write did not complete in time.', $first->await());
            Assert::equals(sec(3), now()->sub($start));
            Assert::true($second->await());
            $fast->close();
            $receiver->close();
            $peer->close();
        });
    }
}
