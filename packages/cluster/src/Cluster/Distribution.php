<?php

declare(strict_types=1);

namespace Thesis\Cluster;

/**
 * How new TCP connections reach the workers.
 *
 * @api
 */
enum Distribution: string
{
    case RoundRobin = 'round-robin';
    case LeastConnections = 'least-connections';
    case ReusePort = 'reuse-port';
}
