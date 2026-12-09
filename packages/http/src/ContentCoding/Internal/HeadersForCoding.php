<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding\Internal;

use Thesis\Http\Headers;

/**
 * @internal
 */
final class HeadersForCoding
{
    public static function encoded(Headers $headers): Headers
    {
        $headers = $headers->without('content-digest', 'repr-digest');
        $etag = $headers->get('etag');

        if ($etag !== null && str_starts_with($etag, '"')) {
            return $headers->with('etag', 'W/' . $etag);
        }

        return $headers;
    }
}
