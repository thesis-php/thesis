<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;

#[Test]
final class StreamWatcherTest
{
    public function completedWaitReleasesTheSocketForItsNextOwner(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $first = new StreamWatcher($pair[0]);
        $second = new StreamWatcher($pair[0]);

        try {
            Assert::true($first->writable());
            stream_socket_shutdown($pair[1], STREAM_SHUT_WR);
            Assert::true($second->readable());
            Assert::same(fread($pair[0], 1), '');
        } finally {
            $first->close();
            $second->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function closingOneOwnerKeepsAnotherOwnersReadRegistered(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $first = new StreamWatcher($pair[0]);
        $second = new StreamWatcher($pair[0]);

        try {
            async(static function (Group $group) use ($first, $second, $pair) {
                $closed = $group->task($first->readable(...));
                $reader = $group->task($second->readable(...));
                checkpoint();
                $first->close();
                Assert::false($closed->await());
                fwrite($pair[1], 'x');
                Assert::true($reader->await());
            });
        } finally {
            $first->close();
            $second->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function nestedLoopPollsTheSameOwnerIndependently(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $watcher = new StreamWatcher($pair[0]);

        try {
            async(static function (Group $group) use ($watcher, $pair) {
                $reader = $group->task($watcher->readable(...));
                checkpoint();
                Assert::true(virtualTime($watcher->writable(...)));
                fwrite($pair[1], 'x');
                Assert::true($reader->await());
            });
        } finally {
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function independentWaitsShareOneSocket(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $watcher = new StreamWatcher($pair[0]);

        try {
            async(static function (Group $group) use ($watcher, $pair) {
                $cancelled = $group->task($watcher->readable(...));
                $readReady = false;
                $first = $group->task(static function () use ($watcher, &$readReady) {
                    return $readReady = $watcher->readable();
                });
                $second = $group->task($watcher->readable(...));
                Assert::true($watcher->writable());
                $cancelled->cancel();

                try {
                    $cancelled->await();
                    Assert::fail('Expected cancellation.');
                } catch (TaskCancelled) {
                }

                checkpoint();
                Assert::false($readReady);
                fwrite($pair[1], 'x');
                Assert::true($first->await());
                Assert::true($second->await());
                Assert::same(fread($pair[0], 1), 'x');

                $first = $group->task($watcher->readable(...));
                $second = $group->task($watcher->readable(...));
                checkpoint();
                $watcher->close();
                Assert::false($first->await());
                Assert::false($second->await());
            });

            $watcher->close();
            Assert::false($watcher->readable());
            Assert::false($watcher->writable());
        } finally {
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
