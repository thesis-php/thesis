<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Exception\UnexpectedEof;
use Thesis\Kafka\Exception\UnexpectedValue;

/**
 * Reads Kafka wire-format primitives from an in-memory byte buffer.
 *
 * @api
 */
final class Reader
{
    /**
     * @var non-negative-int
     */
    private int $offset = 0;

    /**
     * @var non-negative-int
     */
    private readonly int $length;

    public function __construct(
        private readonly string $buffer,
    ) {
        $this->length = \strlen($this->buffer);
    }

    /**
     * Counts the bytes between the cursor and the end of the buffer.
     *
     * @return non-negative-int
     */
    public function remaining(): int
    {
        return max($this->length - $this->offset, 0);
    }

    /**
     * @param non-negative-int $skip
     */
    public function peekInt32(int $skip = 0): int
    {
        return self::signed(self::unsigned('N', $this->peek(4, $skip)), bits: 32);
    }

    /**
     * @param non-negative-int $offset
     */
    public function reset(int $offset): void
    {
        $this->offset = $offset;
    }

    public function readInt8(): int
    {
        return self::signed(\ord($this->read(1)[0]), bits: 8);
    }

    public function readInt16(): int
    {
        return self::signed(self::unsigned('n', $this->read(2)), bits: 16);
    }

    public function readInt32(): int
    {
        return self::signed(self::unsigned('N', $this->read(4)), bits: 32);
    }

    /**
     * @return non-negative-int
     */
    public function readUint32(): int
    {
        return self::unsigned('N', $this->read(4));
    }

    public function readInt64(): int
    {
        /** @var array{1: int} */
        $value = unpack('J', $this->read(8));

        return $value[1];
    }

    /**
     * @return non-negative-int
     */
    public function readUint16(): int
    {
        return self::unsigned('n', $this->read(2));
    }

    public function readFloat64(): float
    {
        /** @var array{1: float} */
        $value = unpack('E', $this->read(8));

        return $value[1];
    }

    public function readBool(): bool
    {
        return $this->readInt8() !== 0;
    }

    /**
     * @return non-negative-int
     * @throws UnexpectedEof
     * @throws UnexpectedValue
     */
    public function readUnsignedVarint(): int
    {
        $at = $this->offset;
        $value = $this->readRawVarint();

        if ($value < 0) {
            throw new UnexpectedValue(\sprintf(
                'Unsigned varint at offset %d is larger than %d',
                $at,
                PHP_INT_MAX,
            ));
        }

        return $value;
    }

    /**
     * @throws UnexpectedEof
     * @throws UnexpectedValue
     */
    public function readVarint(): int
    {
        $value = $this->readRawVarint();

        // The shift is logical: the zigzag value uses all 64 bits.
        return (($value >> 1) & PHP_INT_MAX) ^ -($value & 1);
    }

    public function readString(): string
    {
        $length = $this->readInt16();

        if ($length < 0) {
            throw new UnexpectedValue("A non-nullable string has the negative length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readNullableString(): ?string
    {
        $length = $this->readInt16();

        if ($length === -1) {
            return null;
        }

        if ($length < 0) {
            throw new UnexpectedValue("A nullable string has the invalid length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readCompactString(): string
    {
        $length = $this->readUnsignedVarint();

        if ($length === 0) {
            throw new UnexpectedValue('A non-nullable compact string is null.');
        }

        --$length;

        return $length === 0 ? '' : $this->read($length);
    }

    public function readCompactNullableString(): ?string
    {
        $length = $this->readUnsignedVarint();

        if ($length === 0) {
            return null;
        }

        --$length;

        return $length === 0 ? '' : $this->read($length);
    }

    public function readVarintString(): string
    {
        $length = $this->readVarint();

        if ($length < 0) {
            throw new UnexpectedValue("A non-nullable varint string has the negative length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readBytes(): string
    {
        $length = $this->readInt32();

        if ($length < 0) {
            throw new UnexpectedValue("Non-nullable bytes have the negative length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readNullableBytes(): ?string
    {
        $length = $this->readInt32();

        if ($length === -1) {
            return null;
        }

        if ($length < 0) {
            throw new UnexpectedValue("Nullable bytes have the invalid length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readCompactBytes(): string
    {
        $length = $this->readUnsignedVarint();

        if ($length === 0) {
            throw new UnexpectedValue('Non-nullable compact bytes are null.');
        }

        --$length;

        return $length === 0 ? '' : $this->read($length);
    }

    public function readCompactNullableBytes(): ?string
    {
        $length = $this->readUnsignedVarint();

        if ($length === 0) {
            return null;
        }

        --$length;

        return $length === 0 ? '' : $this->read($length);
    }

    public function readVarintBytes(): ?string
    {
        $length = $this->readVarint();

        if ($length === -1) {
            return null;
        }

        if ($length < 0) {
            throw new UnexpectedValue("Varint bytes have the invalid length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readBytesLength(int $length): string
    {
        if ($length < 0) {
            throw new UnexpectedValue("Bytes have the invalid length {$length}.");
        }

        return $length === 0 ? '' : $this->read($length);
    }

    public function readUuid(): UuidInterface
    {
        return Uuid::fromBytes($this->read(16));
    }

    /**
     * @return non-negative-int
     */
    public function readArrayLength(): int
    {
        $length = $this->readInt32();

        if ($length === -1) {
            throw new UnexpectedValue('A non-nullable array is null.');
        }

        if ($length < 0) {
            throw new UnexpectedValue("An array has the invalid length {$length}.");
        }

        return $length;
    }

    /**
     * @return ?non-negative-int
     */
    public function readNullableArrayLength(): ?int
    {
        $length = $this->readInt32();

        if ($length === -1) {
            return null;
        }

        if ($length < 0) {
            throw new UnexpectedValue("A nullable array has the invalid length {$length}.");
        }

        return $length;
    }

    /**
     * @return non-negative-int
     */
    public function readCompactArrayLength(): int
    {
        $length = $this->readUnsignedVarint();

        if ($length === 0) {
            throw new UnexpectedValue('A non-nullable compact array is null.');
        }

        return $length - 1;
    }

    /**
     * @return ?non-negative-int
     */
    public function readCompactNullableArrayLength(): ?int
    {
        $length = $this->readUnsignedVarint();

        if ($length === 0) {
            return null;
        }

        return $length - 1;
    }

    public function readTaggedFields(): UnknownTags
    {
        $count = $this->readUnsignedVarint();
        $tags = new UnknownTags();

        for ($i = 0; $i < $count; ++$i) {
            $tag = $this->readUnsignedVarint();
            $size = $this->readUnsignedVarint();
            $tags[$tag] = $size === 0 ? '' : $this->read($size);
        }

        return $tags;
    }

    /**
     * @param non-negative-int $length
     * @return non-empty-string
     * @throws UnexpectedEof if fewer than $length bytes remain
     */
    public function read(int $length): string
    {
        if ($this->offset + $length > $this->length) {
            throw new UnexpectedEof(\sprintf(
                'Cannot read %d bytes at offset %d: only %d bytes remain.',
                $length,
                $this->offset,
                $this->length - $this->offset,
            ));
        }

        $chunk = substr($this->buffer, $this->offset, $length);
        $this->offset += $length;

        /** @var non-empty-string */
        return $chunk;
    }

    /**
     * Reads the 64 bits of a varint without zigzag. The bits are read from the
     * buffer in place: a copy of the rest of the buffer makes decoding quadratic.
     *
     * @throws UnexpectedEof
     * @throws UnexpectedValue
     */
    private function readRawVarint(): int
    {
        $at = $this->offset;
        $value = 0;

        for ($shift = 0;; $shift += 7) {
            if ($this->offset >= $this->length) {
                throw new UnexpectedEof(\sprintf(
                    'Varint at offset %d ends after %d byte(s)',
                    $at,
                    $this->offset - $at,
                ));
            }

            $byte = \ord($this->buffer[$this->offset++]);

            // The 10th byte holds only the highest bit of 64. More bits or more bytes do not fit.
            if ($shift === 63 && $byte > 1) {
                throw new UnexpectedValue(\sprintf(
                    'Varint at offset %d does not fit in 64 bits',
                    $at,
                ));
            }

            $value |= ($byte & 0x7F) << $shift;

            if ($byte < 0x80) {
                return $value;
            }
        }
    }

    /**
     * Reads bytes without moving the cursor.
     *
     * @param positive-int $length
     * @param non-negative-int $skip the bytes to skip from the cursor
     * @return non-empty-string
     * @throws UnexpectedEof if fewer than $skip + $length bytes remain
     */
    public function peek(int $length, int $skip = 0): string
    {
        $at = $this->offset + $skip;

        if ($at + $length > $this->length) {
            throw new UnexpectedEof("Cannot peek {$length} bytes at offset {$at}: the buffer ends at {$this->length}.");
        }

        /** @var non-empty-string */
        return substr($this->buffer, $at, $length);
    }

    /**
     * @param 'n'|'N' $format
     * @return non-negative-int
     */
    private static function unsigned(string $format, string $bytes): int
    {
        /** @var array{1: non-negative-int} */
        $value = unpack($format, $bytes);

        return $value[1];
    }

    /**
     * Reads an unsigned value of $bits bits as two's complement.
     *
     * @param 8|16|32 $bits
     */
    private static function signed(int $value, int $bits): int
    {
        return $value >= 1 << ($bits - 1) ? $value - (1 << $bits) : $value;
    }
}
