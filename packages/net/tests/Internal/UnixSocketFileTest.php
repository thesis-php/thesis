<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\Net\SocketListener;

#[Test]
final class UnixSocketFileTest
{
    public function ignoresARegularFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'thesis-net-');
        \assert($path !== false);

        try {
            Assert::null(UnixSocketFile::capture($path));
            chmod($path, 0o755);
            Assert::null(UnixSocketFile::capture($path));
        } finally {
            unlink($path);
        }
    }

    public function closeToleratesAnUnlinkedSocket(): void
    {
        $path = sys_get_temp_dir() . '/thesis-net-' . bin2hex(random_bytes(4));
        $server = SocketListener::listenUnix($path);
        unlink($path);
        $server->close();
        Assert::false(file_exists($path));
    }

    public function closePreservesAFileReplacedByAnotherProcess(): void
    {
        $path = sys_get_temp_dir() . '/thesis-net-' . bin2hex(random_bytes(4));
        $server = SocketListener::listenUnix($path);

        try {
            file_put_contents($path . '.new', 'keep');
            Assert::notSame(lstat($path), false);
            self::renameInAnotherProcess($path . '.new', $path);
            $server->close();
            Assert::same(file_get_contents($path), 'keep');
        } finally {
            @unlink($path);
            @unlink($path . '.new');
        }
    }

    public function bindsThroughADirectoryLinkReplacedByAnotherProcess(): void
    {
        $dir = sys_get_temp_dir() . '/thesis-net-' . bin2hex(random_bytes(4));
        mkdir($dir);
        mkdir($dir . '/old');
        mkdir($dir . '/new');

        try {
            symlink($dir . '/old', $dir . '/link');
            symlink($dir . '/new', $dir . '/next');
            Assert::same(realpath($dir . '/link'), $dir . '/old');
            self::renameInAnotherProcess($dir . '/next', $dir . '/link');
            $server = SocketListener::listenUnix($dir . '/link/socket');
            $server->close();
            Assert::false(file_exists($dir . '/new/socket'));
        } finally {
            @unlink($dir . '/new/socket');
            @unlink($dir . '/next');
            @unlink($dir . '/link');
            rmdir($dir . '/old');
            rmdir($dir . '/new');
            rmdir($dir);
        }
    }

    private static function renameInAnotherProcess(string $from, string $to): void
    {
        // An in-process rename would also clear the PHP caches under test.
        $child = proc_open([PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);', $from, $to], [], $pipes);
        \assert($child !== false);
        Assert::same(proc_close($child), 0);
    }
}
