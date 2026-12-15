<?php

declare(strict_types=1);

namespace Thesis\Cluster;

/**
 * A worker failed to start, exited unexpectedly or failed to stop cleanly.
 *
 * @api
 */
final class ClusterException extends \RuntimeException {}
