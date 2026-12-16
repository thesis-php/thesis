<?php

declare(strict_types=1);

namespace Thesis\Logger;

use Thesis\Async\Cancelled;
use Thesis\Async\FiberLocal;
use Thesis\Io\IoException;
use Thesis\Io\Writer;
use Thesis\Logger\Formatter\Json;

/**
 * Formats and writes records on the calling fiber.
 *
 * @api
 */
final readonly class StreamHandler implements Handler
{
    /**
     * @var FiberLocal<bool>
     */
    private FiberLocal $writing;

    public function __construct(
        private Writer $output,
        private Formatter $formatter = new Json(),
    ) {
        $this->writing = new FiberLocal(false);
    }

    /**
     * @throws IoException if writing the record fails
     * @throws Cancelled if cancellation interrupts the write
     * @throws \Throwable if the formatter throws
     */
    public function handle(\Closure $capture): void
    {
        if ($this->writing->get()) {
            return;
        }

        $this->writing->with(true, function () use ($capture): void {
            $this->output->write($this->formatter->format($capture()) . "\n");
        });
    }

    public function __clone()
    {
        $this->writing = clone $this->writing;
    }
}
