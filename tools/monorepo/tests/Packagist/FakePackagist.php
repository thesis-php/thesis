<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Tests\Packagist;

use Thesis\Monorepo\Internal\MonorepoException;
use Thesis\Monorepo\Internal\Packagist\Packagist;

final class FakePackagist implements Packagist
{
    /**
     * @var list<non-empty-string> the URLs of the repositories registered, in order
     */
    public array $created = [];

    /**
     * @var list<non-empty-string>
     */
    public array $lookups = [];

    /**
     * @param list<string> $packages registered package names
     * @param list<string> $unlisted packages missing from the cached list
     * @param ?string $failing error on an individual lookup or write
     */
    public function __construct(
        private readonly array $packages = [],
        private readonly array $unlisted = [],
        private readonly ?string $failing = null,
    ) {}

    /**
     * @return list<string>
     */
    public function packages(string $vendor): array
    {
        return array_values(array_diff($this->packages, $this->unlisted));
    }

    public function exists(string $package): bool
    {
        $this->lookups[] = $package;
        $this->fail();

        return \in_array($package, $this->packages, strict: true);
    }

    public function create(string $repository): void
    {
        $this->fail();
        $this->created[] = $repository;
    }

    public function hook(): array
    {
        $this->fail();

        return ['url' => self::HOOK_URL . '?username=thesis', 'content_type' => 'json', 'secret' => 'token'];
    }

    private function fail(): void
    {
        if ($this->failing !== null) {
            throw new MonorepoException($this->failing);
        }
    }
}
