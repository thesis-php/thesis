<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use function Thesis\exceptionally;

/**
 * @internal
 */
final readonly class RecordingFile
{
    private const string DIRECTORY = 'var/traces';

    /**
     * @param ?non-empty-string $file
     */
    public static function open(?string $file): self
    {
        if ($file === null) {
            $configured = getenv('THESIS_TRACE_FILE');
            $file = $configured === false || $configured === '' ? null : $configured;
        }

        try {
            if ($file !== null) {
                return new self($file, exceptionally(static fn() => fopen($file, 'w')));
            }

            self::prepareDirectory();

            return self::createTimestamped();
        } catch (\ErrorException $error) {
            throw new \RuntimeException("Cannot open trace recording: {$error->getMessage()}", previous: $error);
        }
    }

    /**
     * @var non-empty-string
     */
    public string $path;

    /**
     * @param non-empty-string $path
     * @param resource $stream
     */
    private function __construct(
        string $path,
        public mixed $stream,
    ) {
        $resolved = realpath($path);
        $this->path = $resolved === false ? $path : $resolved;
    }

    public function close(): void
    {
        @fclose($this->stream);
    }

    private static function prepareDirectory(): void
    {
        if (is_dir(self::DIRECTORY)) {
            return;
        }

        try {
            exceptionally(static fn() => mkdir(self::DIRECTORY, 0o700, recursive: true));
        } catch (\ErrorException $error) {
            if (!is_dir(self::DIRECTORY)) {
                throw $error;
            }
        }

        self::createIgnoreFile();
    }

    private static function createIgnoreFile(): void
    {
        $path = self::DIRECTORY . '/.gitignore';
        $stream = self::createExclusive($path);

        if ($stream === null) {
            return;
        }

        try {
            if (exceptionally(static fn() => fwrite($stream, "*\n")) !== 2) {
                throw new \RuntimeException("Cannot write {$path}.");
            }
        } finally {
            @fclose($stream);
        }
    }

    private static function createTimestamped(): self
    {
        $stamp = date('Y-m-d\TH-i-s');
        $mask = umask(0o077);

        try {
            for ($index = 0;; ++$index) {
                $suffix = $index === 0 ? '' : '-' . $index;
                $path = self::DIRECTORY . "/{$stamp}{$suffix}.ndjson";
                $html = self::DIRECTORY . "/{$stamp}{$suffix}.html";

                if (file_exists($html) || is_link($html)) {
                    continue;
                }

                $stream = self::createExclusive($path);

                if ($stream !== null) {
                    return new self($path, $stream);
                }
            }
        } finally {
            umask($mask);
        }
    }

    /**
     * @param non-empty-string $path
     * @return resource|null null if the path is already taken
     */
    private static function createExclusive(string $path): mixed
    {
        try {
            return exceptionally(static fn() => fopen($path, 'x'));
        } catch (\ErrorException $error) {
            if (!file_exists($path) && !is_link($path)) {
                throw $error;
            }

            return null;
        }
    }
}
