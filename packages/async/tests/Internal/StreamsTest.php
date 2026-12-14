<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Internal\Loop\Streams;
use function Thesis\Async\Tests\socketPair;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class StreamsTest
{
    public function unbufferedReadsRearmEvenWhenTheSocketStaysReadable(): void
    {
        [$stream, $peer] = socketPair();
        $poll = new Context();
        $streams = new Streams($poll);
        $noop = static fn() => null;

        try {
            fwrite($peer, 'x');
            $first = $streams->add($stream, Event::Read, $noop, unbuffered: true);
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            $events = $poll->getBackend() === Backend::Epoll ? [Event::Read, Event::EdgeTriggered] : [Event::Read];
            Assert::same($watcher->getWatchedEvents(), $events);
            $streams->wakeReady(get_resource_id($stream));
            Assert::false($streams->cancel($first));
            $second = $streams->add($stream, Event::Read, $noop, unbuffered: true);
            $streams->flush();
            Assert::same($poll->wait(ZERO_DURATION), [$watcher]);
            Assert::true($streams->cancel($second));
            \Thesis\Async\checkpoint();
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function aBufferedReaderSharingAWatcherSeesBytesAlreadyInPhp(): void
    {
        [$stream, $peer] = socketPair();
        $poll = new Context();
        $streams = new Streams($poll);
        $noop = static fn() => null;

        try {
            fwrite($peer, 'xy');
            Assert::same(fread($stream, 1), 'x');
            Assert::same(stream_get_meta_data($stream)['unread_bytes'], 1);
            $writer = $streams->add($stream, Event::Write, $noop, unbuffered: true);
            $reader = $streams->add($stream, Event::Read, $noop);
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            Assert::same($watcher->getWatchedEvents(), [Event::Read, Event::Write]);
            Assert::true($streams->cancel($writer));
            Assert::same($poll->wait(ZERO_DURATION), [$watcher]);
            Assert::same($watcher->getWatchedEvents(), [Event::Read]);
            Assert::true($streams->cancel($reader));
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function appliesNewDirectionsAtFlushAfterTheLastWaitWakes(): void
    {
        self::checkDirectionChange(new Context(Backend::Poll));
        self::checkDirectionChange(new Context());
    }

    private static function checkDirectionChange(Context $poll): void
    {
        [$stream, $peer] = socketPair();
        $streams = new Streams($poll);
        $noop = static fn() => null;

        try {
            fwrite($peer, 'x');
            $reader = $streams->add($stream, Event::Read, $noop, unbuffered: true);
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            $before = $watcher->getWatchedEvents();
            $streams->wakeReady(get_resource_id($stream));
            Assert::false($streams->cancel($reader));
            $writer = $streams->add($stream, Event::Write, $noop);
            Assert::same($watcher->getWatchedEvents(), $before);

            $streams->flush();

            Assert::same($watcher->getWatchedEvents(), [Event::Write]);
            Assert::true($streams->cancel($writer));
            Assert::true($streams->isEmpty);
            \Thesis\Async\checkpoint();
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function cancellingOneOfTwoReadsKeepsTheDirectionRegistered(): void
    {
        [$stream, $peer] = socketPair();

        try {
            $noop = static fn() => null;
            $poll = new Context();
            $watched = new Loop\WatchedStream($poll, $stream, Event::Read, 'first', $noop, edgeTriggered: false);
            $watched->add('second', Event::Read, $noop, edgeTriggered: false);
            Assert::false($watched->remove('first'));
            Assert::false($watched->remove('first'));
            Assert::true($watched->remove('second'));
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function removingAWaitChangesOnlyItsOwnDirection(): void
    {
        [$stream, $peer] = socketPair();
        $poll = new Context();
        $streams = new Streams($poll);
        $noop = static fn() => null;

        try {
            $first = $streams->add($stream, Event::Read, $noop, unbuffered: true);
            $second = $streams->add($stream, Event::Read, $noop, unbuffered: true);
            $writer = $streams->add($stream, Event::Write, $noop, unbuffered: true);
            $hangUp = $streams->add($stream, Event::ReadHangUp, $noop, unbuffered: true);
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            $events = $watcher->getWatchedEvents();
            $edgeTriggered = $poll->getBackend() === Backend::Epoll;
            Assert::true(\in_array(Event::Read, $events, true));
            Assert::true(\in_array(Event::Write, $events, true));
            Assert::same(\in_array(Event::ReadHangUp, $events, true), $edgeTriggered);
            Assert::same(\in_array(Event::EdgeTriggered, $events, true), $edgeTriggered);
            Assert::true($streams->cancel($first));
            Assert::false($streams->cancel($first));
            Assert::same($watcher->getWatchedEvents(), $events);
            Assert::true($streams->cancel($hangUp));
            $events = $edgeTriggered ? [Event::Read, Event::Write, Event::EdgeTriggered] : [Event::Read, Event::Write];
            Assert::same($watcher->getWatchedEvents(), $events);
            Assert::true($streams->cancel($writer));
            $events = $edgeTriggered ? [Event::Read, Event::EdgeTriggered] : [Event::Read];
            Assert::same($watcher->getWatchedEvents(), $events);
            Assert::true($streams->cancel($second));
            Assert::true($streams->isEmpty);
            Assert::false($watcher->isActive());
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function aPeerClosingAPipeWakesEvenTheDirectionThatIsNotReady(): void
    {
        $process = proc_open(
            command: ['sh', '-c', 'exec 0<&-; echo closed'],
            descriptor_spec: [['pipe', 'r'], ['pipe', 'w']],
            pipes: $pipes,
        );
        \assert(\is_resource($process));
        \assert(isset($pipes[0], $pipes[1]));
        [$writer, $reader] = $pipes;

        try {
            Assert::same(stream_get_contents($reader), "closed\n");

            foreach ([[$reader, Event::Write], [$writer, Event::Read]] as [$stream, $direction]) {
                $poll = new Context();
                $streams = new Streams($poll);
                $called = false;
                $streams->add($stream, $direction, static function () use (&$called) {
                    $called = true;
                });
                $other = $direction === Event::Read ? Event::Write : Event::Read;
                $streams->add($stream, $other, static fn() => null);
                Assert::count($poll->wait(ZERO_DURATION), 1);
                $streams->wakeReady(get_resource_id($stream));
                $streams->flush();
                Assert::true($streams->isEmpty);
                \Thesis\Async\checkpoint();
                Assert::true($called);
            }
        } finally {
            fclose($writer);
            fclose($reader);
            proc_close($process);
        }
    }

    public function writableReadinessLeavesReadWaitersPending(): void
    {
        [$stream, $peer] = socketPair();
        $poll = new Context();
        $streams = new Streams($poll);

        try {
            $reader = $streams->add($stream, Event::Read, static fn() => Assert::fail('No bytes were sent.'));
            $writer = $streams->add($stream, Event::Write, static fn() => null);
            Assert::count($poll->wait(ZERO_DURATION), 1);
            $streams->wakeReady(get_resource_id($stream));
            $streams->flush();
            Assert::false($streams->cancel($writer));
            Assert::true($streams->cancel($reader));
            \Thesis\Async\checkpoint();
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }

    public function pollBackendUsesReadabilityForHangUpWaits(): void
    {
        [$stream, $peer] = socketPair();
        $poll = new Context(Backend::Poll);
        $streams = new Streams($poll);

        try {
            $id = $streams->add($stream, Event::ReadHangUp, static fn() => null, unbuffered: true);
            fwrite($peer, 'x');
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            Assert::same($watcher->getWatchedEvents(), [Event::Read]);
            Assert::true($streams->cancel($id));
        } finally {
            fclose($stream);
            fclose($peer);
        }
    }
}
