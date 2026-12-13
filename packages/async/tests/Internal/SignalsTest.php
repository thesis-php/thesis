<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Internal\Loop\Signals;
use function Thesis\Time\ms;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class SignalsTest
{
    public function uncatchableSignalsLeaveThePollerEmpty(): void
    {
        $signals = new Signals(new Context());

        foreach ([SIGKILL, SIGSTOP] as $signal) {
            $error = \Thesis\Async\Tests\thrown(static fn() => $signals->add($signal, static fn() => null));
            Assert::instanceOf($error, \RuntimeException::class);
            Assert::true($signals->isEmpty);
        }
    }

    public function aPipeFailureReportsOnlyTheWarningFromOpeningThatPipe(): void
    {
        $signals = new Signals(new Context());
        $subscribe = static fn() => $signals->add(SIGUSR1, static fn() => null);
        $limits = posix_getrlimit(POSIX_RLIMIT_NOFILE);
        \assert(\is_array($limits) && isset($limits[0], $limits[1]));
        $soft = \is_int($limits[0]) ? $limits[0] : POSIX_RLIMIT_INFINITY;
        $hard = \is_int($limits[1]) ? $limits[1] : POSIX_RLIMIT_INFINITY;

        // Preserve the hard limit so we can restore the soft one.
        if (!posix_setrlimit(POSIX_RLIMIT_NOFILE, 0, $hard)) {
            throw new \RuntimeException('Could not lower the file descriptor limit.');
        }

        try {
            $reported = \Thesis\Async\Tests\thrown($subscribe);
            $warning = error_get_last();
            // A handled warning leaves the previous one in error_get_last() unless the caller clears it.
            set_error_handler(static fn() => true);

            try {
                $silent = \Thesis\Async\Tests\thrown($subscribe);
            } finally {
                restore_error_handler();
            }
        } finally {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
        }
        \assert($warning !== null);
        Assert::same($reported->getMessage(), "Failed to open the self-pipe of the signals: {$warning['message']}.");
        Assert::same($silent->getMessage(), 'Failed to open the self-pipe of the signals: unknown error.');
    }

    public function subscriptionsBoundThePollTimeoutUntilTheLastRelease(): void
    {
        $signals = new Signals(new Context());
        Assert::null($signals->limitTimeout(null));
        $handler = static fn() => null;
        $first = $signals->add(SIGUSR1, $handler);
        $second = $signals->add(SIGUSR1, $handler);
        $third = $signals->add(SIGUSR1, static fn() => null);

        try {
            Assert::equals($signals->limitTimeout(null), ms(100));
            Assert::equals($signals->limitTimeout(ms(10)), ms(10));
            Assert::equals($signals->limitTimeout(ms(500)), ms(100));
            Assert::true($signals->cancel($first));
            Assert::false($signals->cancel($first));
            Assert::true($signals->cancel($second));
            Assert::true($signals->dispatch(true));
            Assert::false($signals->isEmpty);
            Assert::true($signals->cancel($third));
            Assert::true($signals->isEmpty);
        } finally {
            $signals->cancel($first);
            $signals->cancel($second);
            $signals->cancel($third);
        }
    }

    public function pendingDeliveriesWakeThePollerAndDispatchDrainsThePipe(): void
    {
        $poll = new Context();
        $signals = new Signals($poll);
        $calls = [];
        $id = $signals->add(SIGUSR1, static function (int $signal) use (&$calls) {
            $calls[] = $signal;
        });

        try {
            $pipe = new \ReflectionProperty(Signals::class, 'pipe')->getValue($signals);
            \assert(\is_array($pipe) && \is_resource($pipe[0] ?? null));

            foreach ($pipe as $stream) {
                \assert(\is_resource($stream));
                Assert::false(stream_get_meta_data($stream)['blocked']);
            }

            posix_kill(posix_getpid(), SIGUSR1);
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            Assert::true($watcher->isActive());
            $events = $poll->getBackend() === Backend::Epoll ? [Event::Read, Event::EdgeTriggered] : [Event::Read];
            Assert::same($watcher->getWatchedEvents(), $events);
            Assert::true($signals->dispatch(false));
            Assert::same($calls, [SIGUSR1]);
            Assert::same(stream_get_contents($pipe[0]), '');
            Assert::count($poll->wait(ZERO_DURATION), 0);
            Assert::false($signals->dispatch(false));
            posix_kill(posix_getpid(), SIGUSR1);
            Assert::same($poll->wait(ZERO_DURATION), [$watcher]);
            Assert::true($signals->dispatch(true));
            Assert::same($calls, [SIGUSR1, SIGUSR1]);
            Assert::count($poll->wait(ZERO_DURATION), 0);
            Assert::true($signals->dispatch(true));
            $signals->cancel($id);
            Assert::false($watcher->isActive());
        } finally {
            $signals->cancel($id);
        }
    }

    public function signalPipeRemainsReadableOnThePollBackend(): void
    {
        $poll = new Context(Backend::Poll);
        $signals = new Signals($poll);
        $id = $signals->add(SIGUSR1, static fn() => null);

        try {
            posix_kill(posix_getpid(), SIGUSR1);
            $watcher = $poll->wait(ZERO_DURATION)[0] ?? throw new \LogicException('Expected a ready watcher.');
            Assert::same($watcher->getWatchedEvents(), [Event::Read]);
            Assert::true($signals->dispatch(true));
            Assert::count($poll->wait(ZERO_DURATION), 0);
        } finally {
            $signals->cancel($id);
        }
    }
}
