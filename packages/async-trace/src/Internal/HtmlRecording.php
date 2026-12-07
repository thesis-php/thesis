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
    public static function save(string $path): string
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
                self::write($path, $output, withSource: true);
            } finally {
                exceptionally(static fn() => fclose($output));
            }

            exceptionally(static fn() => rename($temporary, $html));
        } finally {
            @unlink($temporary);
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
            $event instanceof Header, $event instanceof Event\TaskStarted, $event instanceof Event\TaskResumed,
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
