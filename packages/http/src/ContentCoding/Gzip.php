<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding;

use Thesis\Http\Body;
use Thesis\Http\ContentCoding\Internal\DeflatingBody;
use Thesis\Http\ContentCoding\Internal\InflatingBody;
use Thesis\Http\ContentDecoder;
use Thesis\Http\ContentEncoder;

/**
 * @api
 */
final class Gzip implements ContentDecoder, ContentEncoder
{
    public array $names {
        get => ['gzip', 'x-gzip'];
    }

    /**
     * @throws \LogicException if ext-zlib is missing
     */
    public function __construct()
    {
        if (!\extension_loaded('zlib')) {
            throw new \LogicException('Gzip content coding requires ext-zlib.');
        }
    }

    public function decode(Body $body, int $maxDecodedBytes): Body
    {
        return new InflatingBody($body, $maxDecodedBytes, ZLIB_ENCODING_GZIP);
    }

    public function encode(Body $body): Body
    {
        return new DeflatingBody($body, ZLIB_ENCODING_GZIP);
    }
}
