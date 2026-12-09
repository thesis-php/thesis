<?php

declare(strict_types=1);

namespace Thesis\Http;

/**
 * @api
 */
interface ContentDecoder
{
    /**
     * @var non-empty-list<non-empty-lowercase-string> stable HTTP coding tokens, canonical name first, then aliases
     */
    public array $names { get; }

    /**
     * Transfers ownership of the source to a new body on success. Closing the result closes the source.
     * The resulting body forwards trailers and drops digests of the source bytes.
     * Enforce the byte limit across all reads, including discard().
     * Report invalid content or excess decoded bytes with ContentCoding\DecodingFailed.
     *
     * @param non-negative-int $maxDecodedBytes
     */
    public function decode(Body $body, int $maxDecodedBytes): Body;
}
