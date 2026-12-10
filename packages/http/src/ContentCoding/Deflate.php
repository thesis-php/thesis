<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding;

use Thesis\Http\BodyReader;
use Thesis\Http\ContentCoding\Internal\DeflatingBodyReader;
use Thesis\Http\ContentCoding\Internal\InflatingBodyReader;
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

    public function decode(BodyReader $body, int $maxDecodedBytes): BodyReader
    {
        return new InflatingBodyReader($body, $maxDecodedBytes, ZLIB_ENCODING_DEFLATE);
    }

    public function encode(BodyReader $body): BodyReader
    {
        return new DeflatingBodyReader($body, ZLIB_ENCODING_DEFLATE);
    }
}
