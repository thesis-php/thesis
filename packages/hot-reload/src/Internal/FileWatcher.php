<?php

declare(strict_types=1);

namespace Thesis\HotReload\Internal;

use Thesis\Async\Channel;
use Thesis\Async\Group;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\exceptionally;
use function Thesis\Time\ms;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 */
final class FileWatcher implements Watcher
{
    /**
     * @var array<array-key, string>
     */
    private array $snapshot = [];

    private ?Duration $changedAt = null;

    /**
     * @param list<string> $paths
     * @param Channel<true> $reload
     */
    public function __construct(
        private readonly array $paths,
        private readonly Duration $debounce,
        private readonly Channel $reload,
    ) {
        if ($debounce->negative) {
            throw new \InvalidArgumentException('The debounce duration must be non-negative.');
        }
    }

    public function run(Group $group): void
    {
        $group->daemon(function () {
            $interval = ms(200);
            $wait = $interval;

            while (!$this->reload->isClosed) {
                delay($wait);
                $current = $this->scan();
                $now = now();

                if ($current !== $this->snapshot) {
                    $this->snapshot = $current;
                    $this->changedAt = $now;
                }

                $wait = $interval;

                if ($this->changedAt === null) {
                    continue;
                }

                $remaining = $this->debounce->sub($now->sub($this->changedAt));

                if ($remaining > ZERO_DURATION) {
                    $wait = min($remaining, $interval);

                    continue;
                }

                $this->changedAt = null;
                $this->reload->trySend(true);
            }
        });
    }

    /**
     * Takes the snapshot for a launch and clears any edits already covered by that launch.
     * Scanning does not suspend.
     */
    public function refresh(): void
    {
        $this->snapshot = $this->scan();
        $this->changedAt = null;
    }

    /**
     * @return array<array-key, string>
     */
    private function scan(): array
    {
        clearstatcache(true);
        $snapshot = [];

        foreach ($this->paths as $path) {
            foreach (self::files($path) as $file) {
                try {
                    // Overlapping watch paths need only one hash per file.
                    // @infection-ignore AssignCoalesce
                    $snapshot[$file] ??= exceptionally(static fn() => hash_file('xxh128', $file));
                } catch (\ErrorException $error) {
                    clearstatcache(true, $file);

                    if (is_file($file)) {
                        throw $error;
                    }
                }
            }
        }

        return $snapshot;
    }

    /**
     * @return \Generator<string>
     */
    private static function files(string $path): \Generator
    {
        if (is_file($path)) {
            yield $path;
        } elseif (is_dir($path)) {
            yield from self::directory($path);
        }
    }

    /**
     * @return \Generator<string>
     */
    private static function directory(string $path): \Generator
    {
        try {
            $entries = exceptionally(static fn() => scandir($path));
        } catch (\ErrorException $error) {
            clearstatcache(true, $path);

            if (is_dir($path)) {
                throw $error;
            }

            return;
        }

        foreach ($entries as $entry) {
            $child = $path . '/' . $entry;

            if ($entry !== '.' && $entry !== '..' && !is_link($child)) {
                yield from self::files($child);
            }
        }
    }
}
