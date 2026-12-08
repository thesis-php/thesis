<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Io\ReadFailed;

/**
 * @internal
 */
final readonly class OpenedFile
{
    /**
     * @var resource
     */
    private mixed $handle;

    /**
     * @var non-negative-int
     */
    public int $size;

    public int $modified;

    public string $identity;

    public bool $canCache;

    public function __construct(string $path)
    {
        error_clear_last();
        $file = @realpath($path);

        if ($file === false || !@is_file($file)) {
            throw new ReadFailed(lastError("Not a regular file: '{$path}'."));
        }
        error_clear_last();
        $handle = @fopen($file, 'r');

        if ($handle === false) {
            throw new ReadFailed(lastError("Cannot open file '{$path}'."));
        }
        error_clear_last();
        $now = time();
        $stat = @fstat($handle);

        if ($stat === false || $stat['size'] < 0 || ($stat['mode'] & 0o170000) !== 0o100000) {
            $message = lastError("Cannot determine the size of file '{$path}'.");
            @fclose($handle);

            throw new ReadFailed($message);
        }

        $this->handle = $handle;
        $this->size = $stat['size'];
        $this->modified = $stat['mtime'];
        // Two writes in the current second can have identical stat fields.
        $this->canCache = $stat['ctime'] < $now;
        $this->identity = implode('-', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
    }

    /**
     * @param positive-int $length
     * @return non-empty-string
     */
    public function readAt(int $offset, int $length): string
    {
        error_clear_last();

        if (ftell($this->handle) !== $offset && @fseek($this->handle, $offset) !== 0) {
            throw new ReadFailed(lastError('Cannot seek in the open file.'));
        }

        $bytes = @fread($this->handle, $length);

        if ($bytes === false || $bytes === '') {
            throw new ReadFailed(lastError('The file ended before its declared length.'));
        }

        return $bytes;
    }
}
