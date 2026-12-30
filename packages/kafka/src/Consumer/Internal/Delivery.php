<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Kafka\Consumer;

/**
 * @internal
 */
final readonly class Delivery
{
    /**
     * @param non-empty-list<Consumer\Record> $batch
     */
    public function __construct(
        public Cursor $cursor,
        public array $batch,
    ) {}
}
