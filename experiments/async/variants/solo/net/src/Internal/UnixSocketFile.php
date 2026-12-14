<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

/**
 * The filesystem entry created by binding a Unix socket.
 *
 * @internal
 */
final readonly class UnixSocketFile
{
    private const int FILE_TYPE_MASK = 0o170000;
    private const int SOCKET = 0o140000;

    /**
     * @param non-empty-string $path
     */
    public static function capture(string $path): ?self
    {
        // Abstract Unix sockets have no directory entry.
        if (str_starts_with($path, "\0")) {
            return null;
        }

        $directory = \dirname($path);
        clearstatcache(true, $directory);
        $directory = realpath($directory);

        if ($directory === false) {
            return null;
        }

        // Keep one leading slash for a socket in /. Linux resolves // to the same directory.
        // @infection-ignore UnwrapRtrim
        $absolutePath = rtrim($directory, '/') . '/' . basename($path);
        $stat = @lstat($absolutePath);

        if ($stat === false || ($stat['mode'] & self::FILE_TYPE_MASK) !== self::SOCKET) {
            return null;
        }

        return new self($absolutePath, $stat['dev'], $stat['ino']);
    }

    private function __construct(
        private string $path,
        private int $device,
        private int $inode,
    ) {}

    public function remove(): void
    {
        clearstatcache(true, $this->path);
        $stat = @lstat($this->path);

        if ($stat !== false && $stat['dev'] === $this->device && $stat['ino'] === $this->inode) {
            @unlink($this->path);
        }
    }
}
