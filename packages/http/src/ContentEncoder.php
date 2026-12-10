<?php

declare(strict_types=1);

namespace Thesis\Http;

/**
 * @api
 */
interface ContentEncoder
{
    /**
     * @var non-empty-list<non-empty-lowercase-string> stable HTTP coding tokens, canonical name first, then aliases
     */
    public array $names { get; }

    /**
     * Transfers ownership of the source to a new body on success. Closing the result closes the source.
     * The resulting body forwards trailers and drops digests of the source bytes.
     * Weaken strong ETags in trailers of the encoded representation.
     */
    public function encode(BodyReader $body): BodyReader;
}
