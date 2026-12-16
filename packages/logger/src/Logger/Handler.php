<?php

declare(strict_types=1);

namespace Thesis\Logger;

/**
 * Receives log calls that pass the logger's level filter.
 *
 * @api
 */
interface Handler
{
    /**
     * Capture the record on the calling fiber before returning, or skip capture when dropping the call.
     * Failures during capture and delivery propagate to the caller.
     *
     * @param \Closure(): Record $capture
     * @param-immediately-invoked-callable $capture
     */
    public function handle(\Closure $capture): void;
}
