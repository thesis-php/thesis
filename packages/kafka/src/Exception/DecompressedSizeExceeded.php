<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Compressor\Codec;
use Thesis\Kafka\Exception;

/**
 * @api
 */
final class DecompressedSizeExceeded extends Exception
{
    /**
     * @param positive-int $limit
     */
    public function __construct(
        public readonly Codec $codec,
        public readonly int $limit,
    ) {
        parent::__construct("The {$codec->name} batch exceeds the decompression limit of {$limit} bytes.");
    }
}
