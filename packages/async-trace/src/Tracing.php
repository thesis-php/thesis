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
final class Tracing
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
     * @param non-empty-string|null $path
     */
    public static function open(
        ?string $path,
        ?bool $history,
        ?string $mount,
        ?Location $location,
    ): self {
        try {
            $parsedMount = Internal\Mount::parse($mount ?? self::environmentPath('THESIS_TRACE_MOUNT'));
            $base = $path ?? self::environmentPath('THESIS_TRACE_PATH') ?? self::DIRECTORY . '/';

            if (str_ends_with($base, '/')) {
                $base .= self::scriptPath();
            }

            $directory = \dirname($base . '.html');
            self::prepareDirectory($directory);
            $root = exceptionally(static fn() => realpath($directory));
            $base = rtrim($root, '/') . '/' . basename($base);
            $history ??= getenv('THESIS_TRACE_HISTORY') === '1';
            $mask = umask(0o077);

            try {
                return self::createRecording($base, $history, $parsedMount, $location);
            } finally {
                umask($mask);
            }
        } catch (\ErrorException $error) {
            throw new \RuntimeException("Cannot open trace recording: {$error->getMessage()}", previous: $error);
        }
    }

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
        private readonly string $path,
        private readonly mixed $stream,
        private readonly string $html,
        private readonly ?Internal\Mount $mount,
        ?Location $location,
    ) {
        $this->detach = attachObserver(new Dispatcher([new JsonWriter($stream, location: $location)]));
        $this->pid = getmypid();

        if (self::$active === null) {
            // Loading the exporter during shutdown can exhaust the remaining PHP memory.
            class_exists(Internal\HtmlRecording::class);
            self::$active = [];
            register_shutdown_function(static function () {
                self::$shutdownMemory = null;
                $deadline = hrtime(true) + self::EXPORT_TIMEOUT_NS;

                foreach (self::$active ?? [] as $tracing) {
                    $tracing->finish($deadline);
                }
            });
        }

        // Leave room to start and supervise the exporter after a PHP memory-limit error.
        self::$shutdownMemory ??= str_repeat(' ', 128 * 1024);
        $this->number = ++self::$lastNumber;
        self::$active[$this->number] = $this;
        $this->report($location === null
            ? 'Started'
            : "Started from {$this->displayPath($location->file)}:{$location->line}");
        $this->reportJsonlPath('Writing JSONL to');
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

        if (getmypid() !== $this->pid) {
            @fclose($this->stream);

            return;
        }

        try {
            exceptionally(fn() => fflush($this->stream));
            Internal\HtmlRecording::save($this->path, $this->html, $deadline, $this->mount);
            $url = 'file://' . str_replace('%2F', '/', rawurlencode($this->displayPath($this->html)));
            $this->report("Open in Studio → {$url}");
        } catch (\Throwable $error) {
            $this->report("Cannot save Trace Studio HTML: {$error->getMessage()}");
            $this->reportJsonlPath('Saved JSONL to');
        } finally {
            @fclose($this->stream);
        }
    }

    private function reportJsonlPath(string $label): void
    {
        $this->report("{$label} {$this->path}");
        $hostPath = $this->displayPath($this->path);

        if ($hostPath !== $this->path) {
            $this->report("JSONL file on host: {$hostPath}");
        }
    }

    private function displayPath(string $path): string
    {
        return $this->mount?->hostPath($path) ?? $path;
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

    /**
     * @return non-empty-string|null
     */
    private static function environmentPath(string $variable): ?string
    {
        $value = getenv($variable);

        return $value === false || $value === '' ? null : $value;
    }

    private static function scriptPath(): string
    {
        $entry = $_SERVER['SCRIPT_FILENAME'] ?? '';

        if (!\is_string($entry) || $entry === '') {
            return 'trace';
        }

        $script = realpath($entry);

        if ($script === false) {
            // PHP can keep a relative SCRIPT_FILENAME after the program changes directory.
            $script = get_included_files()[0] ?? $entry;
        }

        $cwd = rtrim(exceptionally(static fn() => getcwd()), '/') . '/';
        $relative = str_starts_with($script, $cwd) ? substr($script, \strlen($cwd)) : basename($script);

        return str_ends_with($relative, '.php') ? substr($relative, 0, -4) : $relative;
    }

    private static function prepareDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        self::prepareDirectory(\dirname($directory));

        try {
            exceptionally(static fn() => mkdir($directory, 0o700));
        } catch (\ErrorException $error) {
            if (!is_dir($directory)) {
                throw $error;
            }
        }

        if (exceptionally(static fn() => realpath($directory)) === realpath(self::DIRECTORY)) {
            self::createIgnoreFile();
        }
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

    private static function createRecording(
        string $base,
        bool $history,
        ?Internal\Mount $mount,
        ?Location $location,
    ): self {
        if ($history) {
            $base .= '.' . date('Y-m-d\TH-i-s');
        }

        for ($index = 0;; ++$index) {
            $stem = $index === 0 ? $base : $base . ($history ? '-' : '.') . $index;
            $path = $stem . '.jsonl';
            $html = ($history ? $stem : $base) . '.html';

            if ($history) {
                if (file_exists($html) || is_link($html)) {
                    continue;
                }

                $stream = self::createExclusive($path);

                if ($stream === null) {
                    continue;
                }
            } else {
                if (is_link($path) || (file_exists($path) && !is_file($path))) {
                    throw new \RuntimeException("Expected a regular trace file at {$path}.");
                }

                $stream = exceptionally(static fn() => fopen($path, 'ce'));
            }

            try {
                $locked = exceptionally(static function () use ($stream) {
                    $locked = flock($stream, LOCK_EX | LOCK_NB, $blocked);

                    return $blocked === 0 ? $locked : null;
                });

                if ($locked !== null) {
                    exceptionally(static fn() => ftruncate($stream, 0));

                    return new self($path, $stream, $html, $mount, $location);
                }
            } catch (\Throwable $error) {
                @fclose($stream);

                throw $error;
            }

            @fclose($stream);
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
