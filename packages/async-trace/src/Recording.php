<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Dispatcher;
use Thesis\SourceLocation\Location;
use function Thesis\Async\attachObserver;
use function Thesis\exceptionally;

/**
 * @api
 */
final class Recording
{
    private const string DIRECTORY = 'var/traces';
    private const int EXPORT_TIMEOUT_NS = 5 * 1_000_000_000;

    /**
     * @var array<int, self>|null
     */
    private static ?array $active = null;

    private static int $lastNumber = 0;

    private static ?string $shutdownMemory = null;

    /**
     * @internal
     * @param ?non-empty-string $file
     */
    public static function open(?string $file, ?Location $location): self
    {
        if ($file === null) {
            $configured = getenv('THESIS_TRACE_FILE');
            $file = $configured === false || $configured === '' ? null : $configured;
        }

        try {
            if ($file !== null) {
                return new self($file, exceptionally(static fn() => fopen($file, 'w')), $location);
            }

            self::prepareDirectory();

            return self::createTimestamped($location);
        } catch (\ErrorException $error) {
            throw new \RuntimeException("Cannot open trace recording: {$error->getMessage()}", previous: $error);
        }
    }

    /**
     * @var non-empty-string
     */
    private readonly string $path;

    private readonly int|false $pid;

    private readonly int $number;

    /**
     * @var (\Closure(): void)|null
     */
    private ?\Closure $detach;

    /**
     * @param non-empty-string $path
     * @param resource $stream
     */
    private function __construct(
        string $path,
        private readonly mixed $stream,
        ?Location $location,
    ) {
        $this->detach = attachObserver(new Dispatcher([new JsonWriter($stream, location: $location)]));
        $this->pid = getmypid();
        $resolved = realpath($path);
        $this->path = $resolved === false ? $path : $resolved;

        if (self::$active === null) {
            // Loading the exporter during shutdown can exhaust the remaining PHP memory.
            class_exists(Internal\HtmlRecording::class);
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
        $this->number = ++self::$lastNumber;
        self::$active[$this->number] = $this;
        $this->report($location === null ? 'Started' : "Started from {$location}");
        $this->report("Writing JSONL to {$this->path}");
    }

    /**
     * Stops recording and saves the HTML snapshot. Repeated calls have no effect.
     */
    public function stop(): void
    {
        $this->finish();
    }

    private function finish(?float $deadline = null): void
    {
        if ($this->detach === null) {
            return;
        }

        ($this->detach)();
        $this->detach = null;
        unset(self::$active[$this->number]);

        if (self::$active === []) {
            self::$shutdownMemory = null;
        }

        @fclose($this->stream);

        if (getmypid() !== $this->pid) {
            return;
        }

        try {
            $html = Internal\HtmlRecording::save($this->path, $deadline);
            $url = 'file://' . str_replace('%2F', '/', rawurlencode($html));
            $this->report("Open in Studio → {$url}");
        } catch (\Throwable $error) {
            $this->report("Cannot save Trace Studio HTML: {$error->getMessage()}");
            $this->report("Saved JSONL to {$this->path}");
        }
    }

    private function report(string $message): void
    {
        try {
            $badge = "◆ TRACE #{$this->number}";

            if (self::isTerminal() && (string) getenv('NO_COLOR') === '') {
                $badge = "\e[1;36m{$badge}\e[0m";
            }

            @file_put_contents('php://stderr', "{$badge} {$message}\n");
        } catch (\Throwable) {
            // A caller's error handler can throw even for a suppressed warning on a closed stderr.
        }
    }

    private static function isTerminal(): bool
    {
        return \defined('STDERR') && \is_resource(STDERR) && stream_isatty(STDERR) && getenv('TERM') !== 'dumb';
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

    private static function createTimestamped(?Location $location): self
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
                    return new self($path, $stream, $location);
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

    private function __clone() {}
}
