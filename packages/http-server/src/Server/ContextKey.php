<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

/**
 * Identifies a context value by object identity. Keep the key alive as long as any context with its binding.
 *
 * @api
 * @template T
 */
final readonly class ContextKey
{
    /**
     * @param T $default the value returned by a context without a binding for this key
     */
    public function __construct(
        public mixed $default,
    ) {}
}
