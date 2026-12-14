<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/**
 * @internal only explicitly marked generators may release a worker at yield
 */
final readonly class Steps
{
    public function __construct(
        public \Generator $body,
    ) {}

    /**
     * Drive the same operation on a normal stack for direct callers outside the listener.
     *
     * @template T
     * @param \Generator<int, Suspension, null, T> $steps
     * @return T
     */
    public static function blocking(\Generator $steps): mixed
    {
        while ($steps->valid()) {
            try {
                scope()->waitFor($steps->current());
            } catch (\Throwable $e) {
                $steps->throw($e);

                continue;
            }
            $steps->send(null);
        }

        return $steps->getReturn();
    }
}
