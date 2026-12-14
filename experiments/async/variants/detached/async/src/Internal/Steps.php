<?php
declare(strict_types=1);

namespace Thesis\Async\Internal;

/** @internal Only explicitly marked generators may release a worker at yield. */
final readonly class Steps
{
    public function __construct(public \Generator $body) {}

    /** Drive the same operation on a normal stack for direct callers outside the listener. */
    public static function blocking(\Generator $steps): mixed
    {
        $wait = $steps->current();
        while ($steps->valid()) {
            try {
                scope()->waitFor($wait);
            } catch (\Throwable $e) {
                $wait = $steps->throw($e);
                continue;
            }
            $wait = $steps->send(null);
        }
        return $steps->getReturn();
    }
}
