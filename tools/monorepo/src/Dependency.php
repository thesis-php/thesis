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
     * @param list<non-empty-string> $testFiles files from a development dependency to load in isolated tests,
     *     relative to the dependency's directory
     */
    public function __construct(
        public string $name,
        public string $constraint = '*',
        public ?string $purpose = null,
        public array $testFiles = [],
    ) {
        if ($purpose !== null && trim($purpose) === '') {
            throw new \InvalidArgumentException("Missing purpose for dependency {$name}.");
        }
    }
}
