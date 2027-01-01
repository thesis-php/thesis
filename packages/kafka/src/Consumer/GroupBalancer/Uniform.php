<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\GroupBalancer;

use Thesis\Kafka\Consumer\GroupBalancer;

/**
 * @api
 */
final readonly class Uniform implements GroupBalancer
{
    /**
     * @var non-empty-string
     */
    public string $name = 'uniform';
}
