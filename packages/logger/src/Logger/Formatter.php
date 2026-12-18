<?php

declare(strict_types=1);

namespace Thesis\Logger;

/**
 * Formats a log record for stream output.
 *
 * @api
 */
interface Formatter
{
    /**
     * Returns the formatted record. {@see Handler\Stream} appends a newline before writing.
     * A formatting failure reaches the caller before the handler writes any bytes for this record.
     */
    public function format(Record $record): string;
}
