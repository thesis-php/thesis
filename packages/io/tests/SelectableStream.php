<?php

declare(strict_types=1);

namespace Thesis\Io;

/**
 * Always ready. Reads and writes can fail without raising a PHP warning.
 */
final class SelectableStream
{
    public mixed $context = null;

    /**
     * @var list<int>
     */
    public static array $writes = [];

    /**
     * @var false|resource
     */
    private mixed $descriptor = false;

    private bool $fail = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->descriptor = tmpfile();
        $this->fail = $path === 'selectable://fail';
        self::$writes = [];

        return $this->descriptor !== false;
    }

    /**
     * @return false|resource
     */
    public function stream_cast(int $castAs): mixed
    {
        return $this->descriptor;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }

    public function stream_read(int $length): false
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_write(string $bytes): false|int
    {
        self::$writes[] = \strlen($bytes);

        return $this->fail ? false : \strlen($bytes);
    }
}
