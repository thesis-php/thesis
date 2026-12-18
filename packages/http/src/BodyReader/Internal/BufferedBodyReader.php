<?php

declare(strict_types=1);

namespace Thesis\Http\BodyReader\Internal;

use Thesis\Http\BodyReader;

/**
 * @internal
 */
interface BufferedBodyReader extends BodyReader
{
    /**
     * Tries to consume a complete buffered payload within the limit.
     * On a miss, returns null and leaves the cursor unchanged.
     *
     * @param non-negative-int $limit
     * @return ?non-empty-string
     */
    public function tryReadBufferedBody(int $limit): ?string;
}
