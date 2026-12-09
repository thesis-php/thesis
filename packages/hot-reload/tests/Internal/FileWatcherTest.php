<?php

declare(strict_types=1);

namespace Thesis\HotReload\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Channel;
use Thesis\Async\Group;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\virtualTime;
use function Thesis\exceptionally;
use function Thesis\Time\ms;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class FileWatcherTest
{
    public function rejectsNegativeDebounce(): void
    {
        /** @var Channel<true> */
        $reload = new Channel(1);
        Expect::exception(\InvalidArgumentException::class)->withMessage('The debounce duration must be non-negative.');
        new FileWatcher([], ms(-1), $reload);
    }

    public function noticesWhenAnotherProcessRepointsAWatchedSymlink(): void
    {
        $first = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'target-'));
        $second = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'target-'));
        $link = $first . '.link';

        try {
            exceptionally(static function () use ($first, $second, $link) {
                file_put_contents($second, 'replacement');
                symlink($first, $link);
            });
            virtualTime(static fn() => async(static function (Group $group) use ($link, $second) {
                /** @var Channel<true> */
                $reload = new Channel(1);
                $watcher = new FileWatcher([$link], ZERO_DURATION, $reload);
                $watcher->refresh();
                $watcher->run($group);
                // Changing the link in another process leaves PHP's realpath cache intact.
                $process = proc_open(['ln', '-sfn', $second, $link], [], $pipes);
                \assert(\is_resource($process));
                Assert::same(proc_close($process), 0);
                delay(ms(250));
                Assert::same($reload->tryReceive(), true);
            }));
        } finally {
            @unlink($link);
            @unlink($first);
            @unlink($second);
        }
    }

    public function watchesNestedFilesAndSkipsSymlinks(): void
    {
        $root = sys_get_temp_dir() . '/thesis-watch-' . bin2hex(random_bytes(8));
        $outside = $root . '.php';
        $nested = $root . '/src/code.php';

        try {
            exceptionally(static function () use ($root, $outside, $nested) {
                mkdir($root . '/src', recursive: true);
                file_put_contents($root . '/first.php', 'first');
                file_put_contents($nested, 'original');
                file_put_contents($outside, 'outside');
                symlink($outside, $root . '/link');
            });
            virtualTime(static fn() => async(static function (Group $group) use ($root, $outside, $nested) {
                /** @var Channel<true> */
                $reload = new Channel(1);
                $watcher = new FileWatcher([$root], ZERO_DURATION, $reload);
                $watcher->refresh();
                $watcher->run($group);
                exceptionally(static fn() => file_put_contents($outside, 'external edit'));
                delay(ms(250));
                Assert::null($reload->tryReceive());
                exceptionally(static fn() => file_put_contents($nested, 'nested edit'));
                delay(ms(200));
                Assert::same($reload->tryReceive(), true);
            }));
        } finally {
            @unlink($nested);
            @unlink($root . '/first.php');
            @unlink($root . '/link');
            @unlink($outside);
            @rmdir($root . '/src');
            @rmdir($root);
        }
    }

    public function requestsOneReloadAfterSavesAcrossTwoPolls(): void
    {
        $file = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'thesis-hot-reload-'));

        try {
            virtualTime(static fn() => async(static function (Group $group) use ($file) {
                /** @var Channel<true> */
                $reload = new Channel(capacity: 2);
                $watcher = new FileWatcher([$file], ms(350), $reload);
                $watcher->run($group);
                $watcher->refresh();

                exceptionally(static fn() => file_put_contents($file, 'first'));
                delay(ms(250));
                Assert::null($reload->tryReceive());

                exceptionally(static function () use ($file) {
                    file_put_contents($file, 'second');
                    file_put_contents($file, 'last');
                });
                delay(ms(200));
                Assert::null($reload->tryReceive());

                delay(ms(200));
                Assert::null($reload->tryReceive());

                delay(ms(125));
                Assert::same($reload->tryReceive(), true);

                delay(ms(400));
                Assert::null($reload->tryReceive());

                exceptionally(static fn() => file_put_contents($file, 'edit before a manual restart'));
                delay(ms(200));
                $watcher->refresh();

                delay(ms(400));
                Assert::null($reload->tryReceive());
            }));
        } finally {
            @unlink($file);
        }
    }

    public function rechecksFilesWhenDebounceEndsBeforeTheNextPoll(): void
    {
        $file = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'thesis-hot-reload-'));

        try {
            virtualTime(static fn() => async(static function (Group $group) use ($file) {
                /** @var Channel<true> */
                $reload = new Channel(capacity: 2);
                $watcher = new FileWatcher([$file], ms(50), $reload);
                $watcher->run($group);
                $watcher->refresh();

                exceptionally(static fn() => file_put_contents($file, 'first'));
                delay(ms(225));
                Assert::null($reload->tryReceive());

                exceptionally(static fn() => file_put_contents($file, 'last'));
                delay(ms(50));
                Assert::null($reload->tryReceive());

                delay(ms(50));
                Assert::same($reload->tryReceive(), true);

                delay(ms(400));
                Assert::null($reload->tryReceive());
            }));
        } finally {
            @unlink($file);
        }
    }

    public function zeroDebounceRequestsReloadOnTheFirstChangedPoll(): void
    {
        $file = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'thesis-hot-reload-'));

        try {
            virtualTime(static fn() => async(static function (Group $group) use ($file) {
                /** @var Channel<true> */
                $reload = new Channel(capacity: 1);
                $watcher = new FileWatcher([$file], ZERO_DURATION, $reload);
                $watcher->run($group);
                $watcher->refresh();

                $start = now();
                delay(ms(250));
                exceptionally(static fn() => file_put_contents($file, 'edit'));
                Assert::same($reload->receive(), true);
                Assert::equals(now()->sub($start), ms(400));
            }));
        } finally {
            @unlink($file);
        }
    }
}
