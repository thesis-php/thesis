<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Exception\InvalidConfiguration;

/**
 * Writes Kafka wire-format primitives into an in-memory byte buffer.
 *
 * @api
 */
final class Writer implements
    \Countable,
    \Stringable
{
    public function __construct(
        private string $buffer = '',
    ) {}

    public function writeInt8(int $value): void
    {
        $this->buffer .= \chr($value & 0xFF);
    }

    public function writeInt16(int $value): void
    {
        $this->buffer .= pack('n', $value & 0xFFFF);
    }

    public function writeInt32(int $value): void
    {
        $this->buffer .= pack('N', $value & 0xFF_FF_FF_FF);
    }

    public function writeUint32(int $value): void
    {
        $this->buffer .= pack('N', $value);
    }

    public function writeInt64(int $value): void
    {
        $this->buffer .= pack('J', $value);
    }

    public function writeUint16(int $value): void
    {
        $this->buffer .= pack('n', $value);
    }

    public function writeFloat64(float $value): void
    {
        $this->buffer .= pack('E', $value);
    }

    public function writeBool(bool $value): void
    {
        $this->writeInt8($value ? 1 : 0);
    }

    /**
     * A negative value is written as its 64 bits, in 10 bytes.
     */
    public function writeUnsignedVarint(int $value): void
    {
        while (($value & ~0x7F) !== 0) {
            $this->buffer .= \chr(($value & 0x7F) | 0x80);
            // The shift is logical, so a negative value ends after 10 bytes.
            $value = ($value >> 7) & (PHP_INT_MAX >> 6);
        }

        $this->buffer .= \chr($value & 0x7F);
    }

    public function writeVarint(int $value): void
    {
        $this->writeUnsignedVarint(($value << 1) ^ ($value >> 63));
    }

    /**
     * @throws InvalidConfiguration if the string exceeds 32,767 bytes. The buffer stays unchanged.
     */
    public function writeString(string $value): void
    {
        $length = \strlen($value);

        if ($length > 0x7FFF) {
            throw new InvalidConfiguration("Kafka strings with a signed 16-bit length cannot exceed 32767 bytes, got {$length}.");
        }

        $this->writeInt16($length);

        if ($length > 0) {
            $this->buffer .= $value;
        }
    }

    /**
     * @throws InvalidConfiguration if the string exceeds 32,767 bytes. The buffer stays unchanged.
     */
    public function writeNullableString(?string $value): void
    {
        if ($value === null) {
            $this->writeInt16(-1);

            return;
        }

        $this->writeString($value);
    }

    public function writeCompactString(string $value): void
    {
        $length = \strlen($value);
        $this->writeUnsignedVarint($length + 1);

        if ($length > 0) {
            $this->buffer .= $value;
        }
    }

    public function writeCompactNullableString(?string $value): void
    {
        if ($value === null) {
            $this->writeUnsignedVarint(0);

            return;
        }

        $this->writeCompactString($value);
    }

    public function writeVarintString(string $value): void
    {
        $length = \strlen($value);
        $this->writeVarint($length);

        if ($length > 0) {
            $this->buffer .= $value;
        }
    }

    public function writeBytes(string $value): void
    {
        $length = \strlen($value);
        $this->writeInt32($length);

        if ($length > 0) {
            $this->buffer .= $value;
        }
    }

    public function writeNullableBytes(?string $value): void
    {
        if ($value === null) {
            $this->writeInt32(-1);

            return;
        }

        $this->writeBytes($value);
    }

    public function writeCompactBytes(string $value): void
    {
        $length = \strlen($value);
        $this->writeUnsignedVarint($length + 1);

        if ($length > 0) {
            $this->buffer .= $value;
        }
    }

    public function writeCompactNullableBytes(?string $value): void
    {
        if ($value === null) {
            $this->writeUnsignedVarint(0);

            return;
        }

        $this->writeCompactBytes($value);
    }

    public function writeVarintBytes(?string $value): void
    {
        if ($value === null) {
            $this->writeVarint(-1);

            return;
        }

        $length = \strlen($value);
        $this->writeVarint($length);

        if ($length > 0) {
            $this->buffer .= $value;
        }
    }

    public function write(string $value): void
    {
        $this->buffer .= $value;
    }

    public function writeUuid(UuidInterface $value): void
    {
        $this->buffer .= $value->getBytes();
    }

    public function writeArrayLength(int $count): void
    {
        $this->writeInt32($count);
    }

    public function writeNullableArrayLength(?int $count): void
    {
        $this->writeInt32($count ?? -1);
    }

    public function writeCompactArrayLength(int $count): void
    {
        $this->writeUnsignedVarint($count + 1);
    }

    public function writeCompactNullableArrayLength(?int $count): void
    {
        $this->writeUnsignedVarint($count === null ? 0 : $count + 1);
    }

    public function writeTag(int $tag, string $value): void
    {
        $this->writeUnsignedVarint($tag);
        $this->writeUnsignedVarint(\strlen($value));

        if ($value !== '') {
            $this->buffer .= $value;
        }
    }

    public function writeTaggedFields(UnknownTags $tags): void
    {
        $this->writeUnsignedVarint(\count($tags));
        $tags->each($this->writeTag(...));
    }

    public function __toString(): string
    {
        return $this->buffer;
    }

    public function count(): int
    {
        return \strlen($this->buffer);
    }
}
