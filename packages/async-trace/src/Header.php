<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\SourceLocation\Location;

/**
 * @api
 */
final readonly class Header implements \JsonSerializable
{
    public const string SCHEMA = 'https://raw.githubusercontent.com/thesis-php/async-trace/main/resources/trace-0.1.0.schema.json';

    public string $format;

    public string $version;

    public string $schema;

    /**
     * @throws \ValueError if $startedAt is not an RFC 3339 timestamp
     */
    public function __construct(
        public string $startedAt,
        public ?Location $location = null,
    ) {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[Tt](?:[01]\d|2[0-3]):[0-5]\d:(?:[0-5]\d|60)'
            . '(?:\.\d+)?(?:[Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D';

        if (preg_match($pattern, $startedAt, $date) !== 1
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new \ValueError('Expected an RFC 3339 start time.');
        }

        $this->format = 'thesis/async-trace';
        $this->version = JsonWriter::VERSION;
        $this->schema = self::SCHEMA;
    }

    /**
     * @return array{format: string, version: string, '$schema': string, startedAt: string,
     *     location?: array{file: string, line: int}}
     */
    public function jsonSerialize(): array
    {
        $fields = [
            'format' => $this->format,
            'version' => $this->version,
            '$schema' => $this->schema,
            'startedAt' => $this->startedAt,
        ];

        if ($this->location !== null) {
            $fields['location'] = ['file' => $this->location->file, 'line' => $this->location->line];
        }

        return $fields;
    }
}
