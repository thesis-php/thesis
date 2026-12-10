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
final class Deflate implements ContentDecoder, ContentEncoder
{
    public array $names {
        get => ['deflate'];
    }

    /**
     * @throws \LogicException if ext-zlib is missing
     */
    public function __construct()
    {
        if (!self::isSupported()) {
            throw new \LogicException('Deflate content coding requires ext-zlib.');
        }
    }

    public static function isSupported(): bool
    {
        return \extension_loaded('zlib');
    }

    public function decode(Body $body, int $maxDecodedBytes): Body
    {
        return new InflatingBody($body, $maxDecodedBytes, ZLIB_ENCODING_DEFLATE);
    }

    public function encode(Body $body): Body
    {
        return new DeflatingBody($body, ZLIB_ENCODING_DEFLATE);
    }
}
