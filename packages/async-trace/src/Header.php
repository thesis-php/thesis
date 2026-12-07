<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

/**
 * @api
 */
final readonly class Header
{
    public string $format;

    public string $version;

    public function __construct(
        public string $start,
    ) {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[Tt](?:[01]\d|2[0-3]):[0-5]\d:(?:[0-5]\d|60)'
            . '(?:\.\d+)?(?:[Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D';

        if (preg_match($pattern, $start, $date) !== 1
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new \InvalidArgumentException('Expected an RFC 3339 start time.');
        }

        $this->format = 'thesis/async-trace';
        $this->version = JsonWriter::VERSION;
    }
}
