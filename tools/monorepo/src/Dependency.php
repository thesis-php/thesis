<?php

declare(strict_types=1);

namespace Thesis\Monorepo;

/**
 * @api
 */
final readonly class Dependency
{
    /**
     * @param non-empty-string $name Composer package or platform requirement
     * @param non-empty-string $constraint Composer version constraint
     * @param ?non-empty-string $purpose why this package needs the dependency or version constraint
     */
    public function __construct(
        public string $name,
        public string $constraint = '*',
        public ?string $purpose = null,
    ) {
        if ($purpose !== null && trim($purpose) === '') {
            throw new \InvalidArgumentException("Missing purpose for dependency {$name}.");
        }
    }
}
