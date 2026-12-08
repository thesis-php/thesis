<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use function Thesis\exceptionally;

/**
 * @internal
 */
final class RecordingFile
{
    private const string DIRECTORY = 'var/traces';
    private const int EXPORT_TIMEOUT_NS = 5 * 1_000_000_000;

    /**
     * @var array<int, self>|null
     */
    private static ?array $active = null;

    private static ?string $shutdownMemory = null;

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
    private readonly string $path;

    private readonly int|false $pid;

    /**
     * @param non-empty-string $path
     * @param resource $stream
     */
    private function __construct(
        string $path,
        public readonly mixed $stream,
    ) {
        $this->pid = getmypid();
        $resolved = realpath($path);
        $this->path = $resolved === false ? $path : $resolved;

        if (self::$active === null) {
            // Loading the exporter during shutdown can exhaust the remaining PHP memory.
            class_exists(HtmlRecording::class);
            self::$active = [];
            register_shutdown_function(static function () {
                self::$shutdownMemory = null;
                $deadline = hrtime(true) + self::EXPORT_TIMEOUT_NS;

                foreach (self::$active ?? [] as $recording) {
                    $recording->finish($deadline);
                }
            });
        }

        // Leave room to start and supervise the exporter after a PHP memory-limit error.
        self::$shutdownMemory ??= str_repeat(' ', 128 * 1024);
        self::$active[spl_object_id($this)] = $this;
        self::report("Recording: {$this->path}");
    }

    public function finish(?float $deadline = null): void
    {
        if (!\is_resource($this->stream)) {
            return;
        }

        unset(self::$active[spl_object_id($this)]);

        if (self::$active === []) {
            self::$shutdownMemory = null;
        }

        @fclose($this->stream);

        if (getmypid() !== $this->pid) {
            return;
        }

        try {
            $html = HtmlRecording::save($this->path, $deadline);
            $link = self::fileUrl($html);
            self::report("Trace Studio: {$link}");
        } catch (\Throwable $error) {
            self::report("Cannot save Trace Studio HTML: {$error->getMessage()}");
            $link = self::fileUrl($this->path);
            self::report("Trace recording: {$link}");
        }
    }

    private static function report(string $message): void
    {
        try {
            @file_put_contents('php://stderr', $message . "\n");
        } catch (\Throwable) {
            // A caller's error handler can throw even for a suppressed warning on a closed stderr.
        }
    }

    private static function fileUrl(string $path): string
    {
        return 'file://' . str_replace('%2F', '/', rawurlencode($path));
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
                $path = self::DIRECTORY . "/{$stamp}{$suffix}.jsonl";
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
