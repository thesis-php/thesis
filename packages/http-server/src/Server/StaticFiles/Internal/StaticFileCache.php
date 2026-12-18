<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

use Thesis\Http\BodyReader\Internal\OpenedFile;

/**
 * @internal
 */
final class StaticFileCache
{
    /**
     * @var array<string, FileVersion>
     */
    private array $entries = [];

    private int $bytes = 0;

    /**
     * @param non-negative-int $capacity
     */
    public function __construct(
        private readonly int $capacity,
        private readonly ?string $assetBuildId,
    ) {}

    public function lookup(OpenedFile $file): FileVersion
    {
        $key = $file->identity;
        $entry = $file->canCache ? ($this->entries[$key] ?? null) : null;

        if ($entry !== null) {
            unset($this->entries[$key]);

            return $this->entries[$key] = $entry;
        }

        $buffer = null;

        if ($file->size <= 64 * 1024) {
            $buffer = '';

            while (($remaining = $file->size - \strlen($buffer)) > 0) {
                $buffer .= $file->readAt(\strlen($buffer), $remaining);
            }
        }

        // Holding the descriptor prevents inode reuse while its opaque validator can be served.
        $tag = match (true) {
            $buffer !== null => hash('sha256', $buffer),
            $this->assetBuildId !== null => hash('sha256', $this->assetBuildId . "\0" . $key),
            default => bin2hex(random_bytes(16)),
        };
        $tag = '"' . $tag . '"';

        if ($file->size > $this->capacity) {
            $buffer = null;
        }

        $entry = new FileVersion($file, $tag, $buffer);

        if (!$file->canCache) {
            return $entry;
        }

        $this->bytes += \strlen($buffer ?? '');

        while (\count($this->entries) >= 128 || $this->bytes > $this->capacity) {
            $oldest = array_key_first($this->entries);
            \assert($oldest !== null);
            $this->bytes -= \strlen($this->entries[$oldest]->buffer ?? '');
            unset($this->entries[$oldest]);
        }

        return $this->entries[$key] = $entry;
    }
}
