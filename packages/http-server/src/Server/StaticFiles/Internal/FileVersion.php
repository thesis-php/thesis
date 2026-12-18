<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

use Thesis\Http\BodyReader;
use Thesis\Http\BodyReader\Internal\OpenedFile;

/**
 * @internal
 */
final readonly class FileVersion
{
    public function __construct(
        public OpenedFile $file,
        public string $etag,
        public ?string $buffer,
    ) {}

    /**
     * @param non-negative-int $length
     */
    public function slice(int $offset, int $length): BodyReader
    {
        return $this->buffer === null
            ? new FileSlice($this->file, $offset, $length)
            : new BodyReader\Bytes(substr($this->buffer, $offset, $length));
    }
}
