<?php

declare(strict_types=1);

namespace Thesis\Http\BodyReader\Internal;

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

    public static function open(string $path): self
    {
        error_clear_last();
        $file = @realpath($path);

        if ($file === false || !@is_file($file)) {
            throw new ReadFailed(self::lastError("Not a regular file: '{$path}'."));
        }
        $handle = @fopen($file, 'r');

        if ($handle === false) {
            throw new ReadFailed(self::lastError("Cannot open file '{$path}'."));
        }

        return new self($handle, $path);
    }

    /**
     * @param resource $handle
     */
    public function __construct(mixed $handle, string $path)
    {
        error_clear_last();
        $now = time();
        $stat = @fstat($handle);

        if ($stat === false || $stat['size'] < 0 || ($stat['mode'] & 0o170000) !== 0o100000) {
            $message = self::lastError("Cannot determine the size of file '{$path}'.");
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
            throw new ReadFailed(self::lastError('Cannot seek in the open file.'));
        }

        $bytes = @fread($this->handle, $length);

        if ($bytes === false || $bytes === '') {
            throw new ReadFailed(self::lastError('The file ended before its declared length.'));
        }

        return $bytes;
    }

    /**
     * Returns the last suppressed error message without the function name.
     * Call error_clear_last() before that call.
     *
     * @param non-empty-string $default if the call raised nothing
     * @return non-empty-string
     */
    private static function lastError(string $default): string
    {
        $message = error_get_last()['message'] ?? '';
        $message = preg_replace('/^\w+\(\): /', '', $message) ?? $message;

        return $message === '' ? $default : $message;
    }
}
