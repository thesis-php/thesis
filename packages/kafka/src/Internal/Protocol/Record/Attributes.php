<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Protocol\Record;

use Thesis\Kafka\Compressor\Codec;
use Thesis\Kafka\Consumer\TimestampType;
use Thesis\Kafka\Exception\UnexpectedValue;

/**
 * @internal
 */
final readonly class Attributes
{
    /**
     * @throws UnexpectedValue if the attributes name an unknown compression codec
     */
    public static function fromInt(int $value): self
    {
        $codec = $value & 0b111;

        $timestampType = (($value >> 3) & 0b1) === 1
            ? TimestampType::LogAppendTime
            : TimestampType::CreateTime;

        return new self(
            compression: Codec::tryFrom($codec) ?? throw new UnexpectedValue("Unknown compression codec {$codec}."),
            timestampType: $timestampType,
            isTransactional: (($value >> 4) & 0b1) === 1,
            isControlBatch: (($value >> 5) & 0b1) === 1,
        );
    }

    public function __construct(
        public Codec $compression = Codec::None,
        public TimestampType $timestampType = TimestampType::CreateTime,
        public bool $isTransactional = false,
        public bool $isControlBatch = false,
    ) {}

    public function toInt(): int
    {
        return $this->compression->value
            | ($this->timestampType->value << 3)
            | ((int) $this->isTransactional << 4)
            | ((int) $this->isControlBatch << 5);
    }
}
