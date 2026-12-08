<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use Thesis\Async\Event;
use Thesis\Async\Trace\Header;
use Thesis\Async\Trace\TaskEventCodec;
use Thesis\SourceLocation\Location;
use function Thesis\exceptionally;

/**
 * @internal
 */
final class HtmlRecording
{
    public static function save(string $path, ?float $deadline = null): string
    {
        $html = match (true) {
            str_ends_with($path, '.jsonl') => substr($path, 0, -\strlen('.jsonl')) . '.html',
            str_ends_with($path, '.ndjson') => substr($path, 0, -\strlen('.ndjson')) . '.html',
            default => $path . '.html',
        };
        $directory = \dirname($html);
        $temporary = exceptionally(static fn() => tempnam($directory, '.trace-'));

        try {
            $output = exceptionally(static fn() => fopen($temporary, 'w'));

            try {
                if ($deadline === null) {
                    self::write($path, $output, withSource: true);
                } else {
                    self::export($path, $output, $deadline);
                }
            } finally {
                exceptionally(static fn() => fclose($output));
            }

            exceptionally(static fn() => rename($temporary, $html));
        } catch (\Throwable $error) {
            @unlink($temporary);

            throw $error;
        }

        return $html;
    }

    /**
     * @param resource $output
     */
    public static function write(string $path, mixed $output, bool $withSource = false): void
    {
        $viewer = exceptionally(static fn() => file_get_contents(\dirname(__DIR__, 2) . '/resources/trace.html'));
        $parts = explode('<!-- embedded recording -->', $viewer);

        if (\count($parts) !== 2) {
            throw new \RuntimeException('Missing recording placeholder in the bundled viewer.');
        }

        $flags = JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        $name = json_encode(basename($path), $flags);
        $input = exceptionally(static fn() => fopen($path, 'r'));

        try {
            $header = '<script type="application/json" id="trace-data">{"name":' . $name . ',"contents":"';
            self::append($output, $parts[0] . $header);

            $locations = [];

            while (($line = exceptionally(static fn() => ($line = fgets($input)) === false ? null : $line)) !== null) {
                if ($withSource) {
                    $location = self::sourceLocation($line);

                    if ($location !== null) {
                        $locations[$location->file][$location->line] = true;
                    }
                }

                self::append($output, substr(json_encode($line, $flags), 1, -1));
            }

            self::append($output, '"');

            if ($withSource) {
                self::append($output, ',"sources":' . json_encode((object) self::sourceLines($locations), $flags));
            }

            self::append($output, '}</script>' . $parts[1]);
        } finally {
            @fclose($input);
        }
    }

    /**
     * @param resource $output
     */
    private static function export(string $path, mixed $output, float $deadline): void
    {
        if (hrtime(true) >= $deadline) {
            throw new \RuntimeException('The HTML export timed out.');
        }

        if (!\function_exists('proc_terminate') || !\function_exists('proc_get_status')) {
            throw new \RuntimeException('Cannot supervise the HTML exporter.');
        }

        $php = \PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
        $script = \dirname(__DIR__, 2) . '/resources/export.php';
        $process = @proc_open(
            command: [$php, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', $script, '--snapshot', $path],
            descriptor_spec: [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
                3 => $output,
                4 => ['pipe', 'w'],
            ],
            pipes: $pipes,
        );

        if ($process === false) {
            throw new \RuntimeException('Cannot start the HTML exporter.');
        }

        \assert(isset($pipes[4]));

        try {
            while (proc_get_status($process)['running']) {
                if (hrtime(true) >= $deadline) {
                    @proc_terminate($process, 9);

                    throw new \RuntimeException('The HTML export timed out.');
                }

                usleep(10_000);
            }

            stream_set_blocking($pipes[4], false);

            if (fread($pipes[4], 1) !== '1') {
                throw new \RuntimeException('The HTML exporter failed.');
            }
        } finally {
            @fclose($pipes[4]);
            proc_close($process);
        }
    }

    private static function sourceLocation(string $line): ?Location
    {
        try {
            $event = TaskEventCodec::decode($line);
        } catch (\InvalidArgumentException|\JsonException) {
            // Keep the original line in the snapshot even when its source is unknown.
            return null;
        }

        if (($event instanceof Event\TaskBodyEnded || $event instanceof Event\TaskEnded) && $event->error !== null) {
            $file = $event->error->getFile();
            $lineNumber = $event->error->getLine();

            return $file !== '' && $lineNumber > 0 ? new Location($file, $lineNumber) : null;
        }

        return match (true) {
            $event instanceof Event\TaskCreated => $event->location,
            $event instanceof Event\TaskSuspended => $event->caller?->location,
            $event instanceof Header => $event->location,
            $event instanceof Event\TaskStarted, $event instanceof Event\TaskResumed,
            $event instanceof Event\TaskEnded, $event instanceof Event\TaskBodyEnded,
            $event instanceof Event\TaskCancellationRequested => null,
        };
    }

    /**
     * @param array<string, non-empty-array<int, true>> $locations
     * @return array<string, array<int, string>>
     */
    private static function sourceLines(array $locations): array
    {
        $root = exceptionally(static fn() => getcwd());
        $sources = [];

        foreach ($locations as $file => $numbers) {
            if (str_contains($file, "\0")) {
                continue;
            }

            $path = realpath($file);

            if ($path === false || !str_starts_with($path, rtrim($root, '/') . '/')
                || !str_ends_with($path, '.php') || !is_file($path)) {
                continue;
            }

            $stream = @fopen($path, 'r');

            if ($stream === false) {
                continue;
            }

            try {
                $last = max(array_keys($numbers));

                for ($line = 1; $line <= $last + 2 && ($text = fgets($stream)) !== false; ++$line) {
                    for ($offset = -2; $offset <= 2; ++$offset) {
                        if (isset($numbers[$line + $offset])) {
                            $sources[$file][$line] = rtrim($text, "\r\n");
                            break;
                        }
                    }
                }
            } finally {
                @fclose($stream);
            }
        }

        return $sources;
    }

    /**
     * @param resource $output
     */
    private static function append(mixed $output, string $bytes): void
    {
        if (exceptionally(static fn() => fwrite($output, $bytes)) !== \strlen($bytes)) {
            throw new \RuntimeException('Incomplete write to the HTML recording.');
        }
    }
}
