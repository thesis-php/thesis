<?php

declare(strict_types=1);

namespace Thesis\Monorepo;

/**
 * @api
 */
final readonly class Documentation
{
    /**
     * @param non-empty-string $icon Lucide icon name for the documentation site
     */
    public function __construct(
        public ComponentGroup $group,
        public string $icon,
    ) {}
}
