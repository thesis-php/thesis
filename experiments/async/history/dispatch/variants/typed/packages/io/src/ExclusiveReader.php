<?php

declare(strict_types=1);

namespace Thesis\Io;

/**
 * Rejects overlapping reads while the implementation is reading bytes.
 *
 * @api
 */
abstract class ExclusiveReader implements Reader
{
    /**
     * True throughout doRead(), including while it is suspended.
     */
    protected private(set) bool $isReading = false;

    /**
     * @internal Guard a resumable read across all of its steps.
     */
    final protected function beginStepRead(): void
    {
        if ($this->isReading) {
            throw new ConcurrentRead('A read is already in progress.');
        }
        $this->isReading = true;
    }

    final protected function endStepRead(): void
    {
        $this->isReading = false;
    }

    final public function read(int $max): ?string
    {
        if ($this->isReading) {
            throw new ConcurrentRead('A read is already in progress.');
        }

        $this->isReading = true;

        try {
            return $this->doRead($max);
        } finally {
            $this->isReading = false;
        }
    }

    /**
     * @param positive-int $max
     * @return ?non-empty-string null at EOF
     * @throws ConcurrentRead if an underlying reader already has a read in progress
     * @throws ReadFailed on a read failure
     * @throws IoException if the reader is closed before or during the read
     * @throws \Error if the event loop cancels the read
     */
    abstract protected function doRead(int $max): ?string;
}
