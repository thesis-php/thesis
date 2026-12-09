<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

/**
 * Identifies one incoming request across its copies.
 *
 * @api
 */
final readonly class RequestId
{
    /**
     * @param non-empty-string $value
     */
    public function __construct(
        public string $value,
    ) {}

    /**
     * @return non-empty-string
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
