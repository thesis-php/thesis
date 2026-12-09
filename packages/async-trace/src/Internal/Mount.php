<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use function Thesis\exceptionally;

/**
 * @internal
 */
final readonly class Mount
{
    public static function parse(?string $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        $parts = explode(':', $value);
        $host = $parts[0];
        $local = $parts[1] ?? '';

        if ($local === '') {
            $local = exceptionally(static fn() => getcwd());
        }

        if (\count($parts) > 2 || !str_starts_with($host, '/') || !str_starts_with($local, '/')
            || str_contains($value, "\0")) {
            throw new \InvalidArgumentException('Expected an absolute host path, optionally followed by :/local/path.');
        }

        return new self(rtrim($host, '/'), rtrim($local, '/'));
    }

    private function __construct(
        public string $host,
        public string $local,
    ) {}

    public function hostPath(string $path): string
    {
        return str_starts_with($path, $this->local . '/')
            ? $this->host . substr($path, \strlen($this->local))
            : $path;
    }
}
