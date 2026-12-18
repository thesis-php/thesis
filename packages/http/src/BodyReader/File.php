<?php

declare(strict_types=1);

namespace Thesis\Http\BodyReader;

use Thesis\Http\BodyReader\Internal\FileReader;
use Thesis\Http\BodyReader\Internal\OpenedFile;
use Thesis\Io\ReadFailed;

/**
 * Streams a local file, with the size it had when opened.
 *
 * @api
 */
final class File extends FileReader
{
    /**
     * @throws ReadFailed if the path cannot be opened as a regular file or its size cannot be read
     */
    public function __construct(string $path)
    {
        $file = OpenedFile::open($path);
        parent::__construct($file, 0, $file->size);
    }
}
