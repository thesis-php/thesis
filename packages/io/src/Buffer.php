<?php

declare(strict_types=1);

// Use fully qualified functions to avoid namespace lookups on the hot path.
/** @php-cs-fixer-ignore native_function_invocation */

namespace Thesis\Io;

/**
 * In-memory byte buffer with a read cursor and typed binary encoding.
 *
 * Reads advance the cursor instead of cutting the string, so every read is O(1).
 * Writes append to the end. Consumed bytes are discarded lazily in {@see fill()}.
 *
 * Range checks on write are done with {@see assert()}, so they cost nothing
 * when `zend.assertions = -1`.
 *
 * @api
 */
final class Buffer implements \Countable
{
    // PHP 8.6 writes one or two bytes faster by indexing this string than by calling chr() or pack().
    private const string BYTE = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
        . "\x20\x21\x22\x23\x24\x25\x26\x27\x28\x29\x2A\x2B\x2C\x2D\x2E\x2F"
        . "\x30\x31\x32\x33\x34\x35\x36\x37\x38\x39\x3A\x3B\x3C\x3D\x3E\x3F"
        . "\x40\x41\x42\x43\x44\x45\x46\x47\x48\x49\x4A\x4B\x4C\x4D\x4E\x4F"
        . "\x50\x51\x52\x53\x54\x55\x56\x57\x58\x59\x5A\x5B\x5C\x5D\x5E\x5F"
        . "\x60\x61\x62\x63\x64\x65\x66\x67\x68\x69\x6A\x6B\x6C\x6D\x6E\x6F"
        . "\x70\x71\x72\x73\x74\x75\x76\x77\x78\x79\x7A\x7B\x7C\x7D\x7E\x7F"
        . "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8D\x8E\x8F"
        . "\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9D\x9E\x9F"
        . "\xA0\xA1\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xAB\xAC\xAD\xAE\xAF"
        . "\xB0\xB1\xB2\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xBB\xBC\xBD\xBE\xBF"
        . "\xC0\xC1\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF"
        . "\xD0\xD1\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF"
        . "\xE0\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF"
        . "\xF0\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA\xFB\xFC\xFD\xFE\xFF";

    /**
     * Consumed bytes are discarded on {@see fill()} once their amount reaches this value.
     */
    private const int COMPACT_THRESHOLD = 64 * 1024;
    private const string VARINT_EOF = 'Unexpected end of varint.';

    private int $offset = 0;

    // Assigning all formats in every constructor slowed Kafka/protobuf decoding by 5-9%.
    // Keep the big-endian default here and select each format only when needed.
    private bool $big = true;

    /**
     * Whether a {@see flush()} waits for its writer: a second one would put its bytes back before those of the first.
     */
    private bool $flushing = false;

    /**
     * @param positive-int $chunkSize max number of bytes requested from a {@see Reader} at once in {@see fill()}
     */
    public function __construct(
        public readonly Order $order = Order::Network,
        private string $bytes = '',
        private readonly int $chunkSize = 64 * 1024,
    ) {
        if ($order === Order::Little) {
            $this->big = false;
        }
    }

    /**
     * Number of unread bytes.
     */
    public function count(): int
    {
        /** @var non-negative-int Countable::count() is declared so */
        return \strlen($this->bytes) - $this->offset;
    }

    // ---------------------------------------------------------------- read

    /**
     * Reads exactly $length bytes, an empty string for 0.
     *
     * @param non-negative-int $length
     * @return ($length is positive-int ? non-empty-string : string)
     * @throws UnexpectedEof if the requested bytes are unavailable
     */
    public function read(int $length): string
    {
        $offset = $this->offset;
        $end = $offset + $length;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof($length);
        }

        $this->offset = $end;

        return \substr($this->bytes, $offset, $length);
    }

    /**
     * @param non-negative-int $length
     * @throws UnexpectedEof if the requested bytes are unavailable
     */
    public function skip(int $length): void
    {
        $end = $this->offset + $length;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof($length);
        }

        $this->offset = $end;
    }

    /**
     * Returns all unread bytes and clears the buffer.
     */
    public function drain(): string
    {
        $bytes = $this->bytes;
        $this->bytes = '';

        // An offset of -1 is impossible. Calling substr() at zero would only slow down a full drain.
        // @infection-ignore DecrementInteger
        if ($this->offset !== 0) {
            $bytes = \substr($bytes, $this->offset);
            $this->offset = 0;
        }

        return $bytes;
    }

    /**
     * Returns $length bytes starting $offset bytes after the cursor, without advancing it.
     *
     * @param non-negative-int $length
     * @param non-negative-int $offset
     * @throws UnexpectedEof if the requested bytes are unavailable
     */
    public function peek(int $length, int $offset = 0): string
    {
        if (\strlen($this->bytes) - $this->offset < $offset + $length) {
            throw $this->eof($offset + $length);
        }

        return \substr($this->bytes, $this->offset + $offset, $length);
    }

    /**
     * Reads $length bytes into a new buffer of the same byte order,
     * e.g. to decode a length-delimited nested message in isolation.
     *
     * @param non-negative-int $length
     * @throws UnexpectedEof if the requested bytes are unavailable
     */
    public function slice(int $length): self
    {
        $offset = $this->offset;
        $end = $offset + $length;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof($length);
        }

        // clone skips the constructor
        $slice = clone $this;
        $slice->bytes = \substr($this->bytes, $offset, $length);
        $slice->offset = 0;

        // A buffer is sliced during a flush only by another fiber: the check is cheaper than a write on every slice.
        if ($this->flushing) {
            $slice->flushing = false;
        }

        $this->offset = $end;

        return $slice;
    }

    /**
     * Reads bytes up to the delimiter, consumes the delimiter and returns the bytes before it.
     * Returns null and consumes nothing if the delimiter is not buffered.
     *
     * @param non-empty-string $delimiter
     */
    public function readUntil(string $delimiter): ?string
    {
        $offset = $this->offset;
        $pos = \strpos($this->bytes, $delimiter, $offset);

        if ($pos === false) {
            return null;
        }

        $bytes = \substr($this->bytes, $offset, $pos - $offset);
        $this->offset = $pos + \strlen($delimiter);

        return $bytes;
    }

    /**
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readInt8(): int
    {
        $offset = $this->offset;
        $byte = \ord($this->bytes[$offset] ?? throw $this->eof(1));
        $this->offset = $offset + 1;

        // sign extension: 0x80..0xFF become -128..-1, faster than a comparison
        return ($byte ^ 0x80) - 0x80;
    }

    /**
     * @return int<0, 255>
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readUint8(): int
    {
        $offset = $this->offset;
        $byte = \ord($this->bytes[$offset] ?? throw $this->eof(1));
        $this->offset = $offset + 1;

        return $byte;
    }

    /**
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readInt16(): int
    {
        $offset = $this->offset;
        // the bounds check is folded into the fetch of the last byte
        $byte = \ord($this->bytes[$offset + 1] ?? throw $this->eof(2));
        $this->offset = $offset + 2;

        // sign extension, as in readInt8()
        return (($this->big
            ? \ord($this->bytes[$offset]) << 8 | $byte
            : $byte << 8 | \ord($this->bytes[$offset])) ^ 0x8000) - 0x8000;
    }

    /**
     * @return int<0, 65535>
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readUint16(): int
    {
        $offset = $this->offset;
        // the bounds check is folded into the fetch of the last byte
        $byte = \ord($this->bytes[$offset + 1] ?? throw $this->eof(2));
        $this->offset = $offset + 2;

        return $this->big
            ? \ord($this->bytes[$offset]) << 8 | $byte
            : $byte << 8 | \ord($this->bytes[$offset]);
    }

    /**
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readInt32(): int
    {
        $offset = $this->offset;
        $end = $offset + 4;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof(4);
        }

        $this->offset = $end;

        /** @var array{1: int} */
        $value = \unpack($this->big ? 'l>' : 'l<', $this->bytes, $offset);

        return $value[1];
    }

    /**
     * @return int<0, 4294967295>
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readUint32(): int
    {
        $offset = $this->offset;
        $end = $offset + 4;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof(4);
        }

        $this->offset = $end;

        /** @var array{1: int<0, 4294967295>} */
        $value = \unpack($this->big ? 'L>' : 'L<', $this->bytes, $offset);

        return $value[1];
    }

    /**
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readInt64(): int
    {
        $offset = $this->offset;
        $end = $offset + 8;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof(8);
        }

        $this->offset = $end;

        /** @var array{1: int} */
        $value = \unpack($this->big ? 'q>' : 'q<', $this->bytes, $offset);

        return $value[1];
    }

    /**
     * @return non-negative-int
     * @throws \OverflowException if the value exceeds PHP_INT_MAX
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readUint64(): int
    {
        $offset = $this->offset;
        $end = $offset + 8;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof(8);
        }

        /** @var array{1: int} */
        $value = \unpack($this->big ? 'Q>' : 'Q<', $this->bytes, $offset);

        if ($value[1] < 0) {
            throw new \OverflowException('Uint64 value exceeds PHP_INT_MAX.');
        }

        $this->offset = $end;

        return $value[1];
    }

    /**
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readFloat(): float
    {
        $offset = $this->offset;
        $end = $offset + 4;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof(4);
        }

        $this->offset = $end;

        /** @var array{1: float} */
        $value = \unpack($this->big ? 'f>' : 'f<', $this->bytes, $offset);

        return $value[1];
    }

    /**
     * @throws UnexpectedEof if too few bytes remain for the value
     */
    public function readDouble(): float
    {
        $offset = $this->offset;
        $end = $offset + 8;

        if ($end > \strlen($this->bytes)) {
            throw $this->eof(8);
        }

        $this->offset = $end;

        /** @var array{1: float} */
        $value = \unpack($this->big ? 'd>' : 'd<', $this->bytes, $offset);

        return $value[1];
    }

    /**
     * Reads an unsigned LEB128 varint (protobuf varint, Kafka unsigned varint) of up to 10 bytes.
     * Values above PHP_INT_MAX are returned as their 64-bit two's complement pattern (negative int).
     *
     * @throws \OverflowException if the varint does not fit into 64 bits
     * @throws UnexpectedEof if the varint is incomplete
     */
    public function readUvarint(): int
    {
        $offset = $this->offset;
        $byte = \ord($this->bytes[$offset] ?? throw new UnexpectedEof(self::VARINT_EOF));

        // Most tags and lengths take one or two bytes.
        if ($byte < 0x80) {
            $this->offset = $offset + 1;

            return $byte;
        }

        $value = $byte & 0x7F;
        $byte = \ord($this->bytes[++$offset] ?? throw new UnexpectedEof(self::VARINT_EOF));

        if ($byte < 0x80) {
            $this->offset = $offset + 1;

            return $value | $byte << 7;
        }

        $value |= ($byte & 0x7F) << 7;

        for ($shift = 14; $shift < 63; $shift += 7) {
            $byte = \ord($this->bytes[++$offset] ?? throw new UnexpectedEof(self::VARINT_EOF));

            if ($byte < 0x80) {
                $this->offset = $offset + 1;

                return $value | $byte << $shift;
            }

            $value |= ($byte & 0x7F) << $shift;
        }

        // Only bit 63 fits in the tenth byte. A continuation bit here also means overflow.
        $byte = \ord($this->bytes[++$offset] ?? throw new UnexpectedEof(self::VARINT_EOF));

        if ($byte > 1) {
            throw new \OverflowException('Varint overflows 64 bits.');
        }

        $this->offset = $offset + 1;

        return $value | $byte << 63;
    }

    /**
     * Reads a zigzag-encoded signed varint (protobuf sint32/sint64, Kafka varint/varlong).
     *
     * @throws \OverflowException if the varint does not fit into 64 bits
     * @throws UnexpectedEof if the varint is incomplete
     */
    public function readVarint(): int
    {
        $unsigned = $this->readUvarint();

        // 0, 1, 2, 3, ... decode to 0, -1, 1, -2, ...: branchless, faster than a comparison
        return ($unsigned >> 1 & PHP_INT_MAX) ^ -($unsigned & 1);
    }

    // --------------------------------------------------------------- write

    public function write(string $bytes): self
    {
        $this->bytes .= $bytes;

        return $this;
    }

    public function writeInt8(int $value): self
    {
        \assert($value >= -0x80 && $value <= 0x7F, \sprintf('Expected an int8 value, got %d.', $value));
        $this->bytes .= self::BYTE[$value & 0xFF];

        return $this;
    }

    public function writeUint8(int $value): self
    {
        \assert($value >= 0 && $value <= 0xFF, \sprintf('Expected a uint8 value, got %d.', $value));
        $this->bytes .= self::BYTE[$value];

        return $this;
    }

    public function writeInt16(int $value): self
    {
        \assert($value >= -0x8000 && $value <= 0x7FFF, \sprintf('Expected an int16 value, got %d.', $value));

        $this->bytes .= $this->big
            ? self::BYTE[$value >> 8 & 0xFF] . self::BYTE[$value & 0xFF]
            : self::BYTE[$value & 0xFF] . self::BYTE[$value >> 8 & 0xFF];

        return $this;
    }

    public function writeUint16(int $value): self
    {
        \assert($value >= 0 && $value <= 0xFFFF, \sprintf('Expected a uint16 value, got %d.', $value));

        $this->bytes .= $this->big
            ? self::BYTE[$value >> 8] . self::BYTE[$value & 0xFF]
            : self::BYTE[$value & 0xFF] . self::BYTE[$value >> 8];

        return $this;
    }

    public function writeInt32(int $value): self
    {
        \assert(
            assertion: $value >= -0x80_00_00_00 && $value <= 0x7F_FF_FF_FF,
            description: \sprintf('Expected an int32 value, got %d.', $value),
        );
        $this->bytes .= $this->big ? \pack('l>', $value) : \pack('l<', $value);

        return $this;
    }

    public function writeUint32(int $value): self
    {
        \assert($value >= 0 && $value <= 0xFF_FF_FF_FF, \sprintf('Expected a uint32 value, got %d.', $value));
        $this->bytes .= $this->big ? \pack('L>', $value) : \pack('L<', $value);

        return $this;
    }

    public function writeInt64(int $value): self
    {
        $this->bytes .= $this->big ? \pack('q>', $value) : \pack('q<', $value);

        return $this;
    }

    /**
     * @param non-negative-int $value
     */
    public function writeUint64(int $value): self
    {
        $this->bytes .= $this->big ? \pack('Q>', $value) : \pack('Q<', $value);

        return $this;
    }

    public function writeFloat(float $value): self
    {
        $this->bytes .= $this->big ? \pack('f>', $value) : \pack('f<', $value);

        return $this;
    }

    public function writeDouble(float $value): self
    {
        $this->bytes .= $this->big ? \pack('d>', $value) : \pack('d<', $value);

        return $this;
    }

    /**
     * Writes an unsigned LEB128 varint. A negative $value is written as its 64-bit two's complement pattern (10 bytes),
     * which is how protobuf encodes negative int32/int64.
     */
    public function writeUvarint(int $value): self
    {
        if ($value < 0) {
            // Negative patterns always take ten bytes. C keeps the low byte of each argument.
            // The sign bit already sets the continuation bit of the ninth byte.
            $this->bytes .= \pack(
                'C10',
                $value | 0x80,
                $value >> 7 | 0x80,
                $value >> 14 | 0x80,
                $value >> 21 | 0x80,
                $value >> 28 | 0x80,
                $value >> 35 | 0x80,
                $value >> 42 | 0x80,
                $value >> 49 | 0x80,
                $value >> 56,
                1,
            );
        } elseif ($value < 0x80) {
            $this->bytes .= self::BYTE[$value];
        } elseif ($value < 0x4000) {
            $this->bytes .= self::BYTE[$value & 0x7F | 0x80] . self::BYTE[$value >> 7];
        } else {
            // Both leading bytes have a continuation bit.
            $bytes = self::BYTE[$value & 0x7F | 0x80] . self::BYTE[$value >> 7 & 0x7F | 0x80];
            $value >>= 14;

            while ($value >= 0x80) {
                $bytes .= self::BYTE[$value & 0x7F | 0x80];
                $value >>= 7;
            }

            $this->bytes .= $bytes . self::BYTE[$value];
        }

        return $this;
    }

    /**
     * Writes a zigzag-encoded signed varint (protobuf sint32/sint64, Kafka varint/varlong).
     */
    public function writeVarint(int $value): self
    {
        // 0, -1, 1, -2, ... encode to 0, 1, 2, 3, ...: branchless, as in readVarint()
        // PHP shifts right by 64 and more as by 63: the sign fills every bit.
        // @infection-ignore IncrementInteger
        return $this->writeUvarint($value << 1 ^ $value >> 63);
    }

    // ------------------------------------------------------ reserve/patch

    /**
     * Appends $length zero bytes and returns a mark pointing at them, to be patched later,
     * e.g. with a length that is unknown until the payload is written.
     *
     *     $mark = $buffer->reserve(4);
     *     // write payload...
     *     $buffer->patchUint32($mark, $buffer->sizeSince($mark) - 4);
     *
     * Marks are invalidated by {@see fill()}, {@see flush()} and {@see drain()}.
     *
     * @param non-negative-int $length
     * @return non-negative-int
     */
    public function reserve(int $length): int
    {
        $mark = \strlen($this->bytes);
        // AMQP frames and field tables reserve a four-byte length before writing the payload.
        $this->bytes .= $length === 4 ? "\0\0\0\0" : \str_repeat("\0", $length);

        return $mark;
    }

    /**
     * Number of bytes written starting from the mark.
     *
     * @param non-negative-int $mark
     * @return non-negative-int
     */
    public function sizeSince(int $mark): int
    {
        \assert($mark <= \strlen($this->bytes), 'Invalid mark.');

        /** @var non-negative-int */
        return \strlen($this->bytes) - $mark;
    }

    /**
     * @param non-negative-int $mark
     */
    public function patchUint8(int $mark, int $value): void
    {
        \assert($value >= 0 && $value <= 0xFF, \sprintf('Expected a uint8 value, got %d.', $value));
        \assert($mark + 1 <= \strlen($this->bytes), 'Invalid mark.');
        $this->bytes[$mark] = self::BYTE[$value];
    }

    /**
     * @param non-negative-int $mark
     */
    public function patchUint16(int $mark, int $value): void
    {
        \assert($value >= 0 && $value <= 0xFFFF, \sprintf('Expected a uint16 value, got %d.', $value));
        \assert($mark + 2 <= \strlen($this->bytes), 'Invalid mark.');

        if ($this->big) {
            $this->bytes[$mark] = self::BYTE[$value >> 8];
            $this->bytes[$mark + 1] = self::BYTE[$value & 0xFF];
        } else {
            $this->bytes[$mark] = self::BYTE[$value & 0xFF];
            $this->bytes[$mark + 1] = self::BYTE[$value >> 8];
        }
    }

    /**
     * @param non-negative-int $mark
     */
    public function patchUint32(int $mark, int $value): void
    {
        \assert($value >= 0 && $value <= 0xFF_FF_FF_FF, \sprintf('Expected a uint32 value, got %d.', $value));
        \assert($mark + 4 <= \strlen($this->bytes), 'Invalid mark.');

        // String offset assignment overwrites in place while the string is not shared.
        if ($this->big) {
            $this->bytes[$mark] = self::BYTE[$value >> 24];
            $this->bytes[$mark + 1] = self::BYTE[$value >> 16 & 0xFF];
            $this->bytes[$mark + 2] = self::BYTE[$value >> 8 & 0xFF];
            $this->bytes[$mark + 3] = self::BYTE[$value & 0xFF];
        } else {
            $this->bytes[$mark] = self::BYTE[$value & 0xFF];
            $this->bytes[$mark + 1] = self::BYTE[$value >> 8 & 0xFF];
            $this->bytes[$mark + 2] = self::BYTE[$value >> 16 & 0xFF];
            $this->bytes[$mark + 3] = self::BYTE[$value >> 24];
        }
    }

    /**
     * @param non-negative-int $mark
     * @param non-negative-int $value
     */
    public function patchUint64(int $mark, int $value): void
    {
        \assert($mark + 8 <= \strlen($this->bytes), 'Invalid mark.');
        $bytes = $this->big ? \pack('Q>', $value) : \pack('Q<', $value);

        for ($i = 0; $i < 8; ++$i) {
            $this->bytes[$mark + $i] = $bytes[$i];
        }
    }

    // ---------------------------------------------------------------- I/O

    /**
     * Reads from $reader until at least $length unread bytes are buffered. If a read throws, the bytes read
     * before stay buffered: nothing is lost, as a read that throws has taken nothing.
     *
     * @throws IoException if $reader->read() fails, for example with {@see ReadFailed} or {@see StreamClosed}
     * @throws ConcurrentRead if $reader rejects an overlapping read
     * @throws \Error if the reader's event loop cancels the read
     * @throws UnexpectedEof if the reader ends before $length bytes are buffered
     */
    public function fill(Reader $reader, int $length): void
    {
        $missing = $length - \strlen($this->bytes) + $this->offset;

        if ($missing <= 0) {
            return;
        }

        // Compaction only frees the memory of the bytes read: the unread bytes are the same with it and without.
        // @infection-ignore MethodCallRemoval
        $this->compact();

        do {
            $this->bytes .= $reader->read(\max($missing, $this->chunkSize)) ?? throw new UnexpectedEof();
            // Counted again: another fiber may have read from the buffer while the read waited.
            $missing = $length - \strlen($this->bytes) + $this->offset;
        } while ($missing > 0);
    }

    /**
     * Reads from $reader until the delimiter is buffered, e.g. to read a line of a text protocol:
     *
     *     $buffer->fillUntil($reader, "\r\n");
     *     $line = $buffer->readUntil("\r\n");
     *
     * @param non-empty-string $delimiter
     * @param positive-int $maxLength max number of unread bytes to buffer while searching
     * @throws IoException if $reader->read() fails, for example with {@see ReadFailed} or {@see StreamClosed}
     * @throws ConcurrentRead if $reader rejects an overlapping read
     * @throws \OverflowException if the delimiter is not found within $maxLength bytes
     * @throws \Error if the reader's event loop cancels the read
     * @throws UnexpectedEof if the reader ends before the delimiter
     */
    public function fillUntil(Reader $reader, string $delimiter, int $maxLength = 64 * 1024): void
    {
        // number of unread bytes already searched, so that they are not rescanned after each chunk
        $scanned = 0;

        while (true) {
            $pos = \strpos($this->bytes, $delimiter, $this->offset + $scanned);

            if ($pos !== false) {
                if ($pos + \strlen($delimiter) - $this->offset > $maxLength) {
                    break;
                }

                return;
            }

            $available = $this->count();

            if ($available >= $maxLength) {
                break;
            }

            // keep a tail for a delimiter split between chunks
            // A longer tail only searches longer: the delimiter is found anyway.
            // @infection-ignore Plus, DecrementInteger
            $scanned = \max(0, $available - \strlen($delimiter) + 1);
            // Compaction only frees the memory of the bytes read: the unread bytes are the same with it and without.
            // @infection-ignore MethodCallRemoval
            $this->compact();
            /** @var positive-int $missing $available < $maxLength here */
            $missing = $maxLength - $available;
            $searched = $this->bytes;
            $offset = $this->offset;
            $bytes = $reader->read(\min($this->chunkSize, $missing)) ?? throw new UnexpectedEof();

            // Another fiber may have changed the buffer while the read waited: then everything is searched again.
            // The string is compared by identity first, so it costs nothing while no one has touched it.
            if ($this->bytes !== $searched || $this->offset !== $offset) {
                $scanned = 0;
            }

            // Released before the append, which would otherwise copy the string.
            unset($searched);
            $this->bytes .= $bytes;
        }

        throw new \OverflowException(\sprintf('Delimiter not found within %d bytes.', $maxLength));
    }

    /**
     * Writes all unread bytes and clears the buffer. On failure, it restores the bytes ahead of
     * anything another fiber added during the wait. Retry only if the writer wrote nothing.
     *
     * @throws IoException if $writer->write() fails
     * @throws \LogicException if another fiber is flushing this buffer
     * @throws \Error if the writer's event loop cancels the write
     */
    public function flush(Writer $writer): void
    {
        if ($this->flushing) {
            throw new \LogicException('Another fiber is flushing the buffer.');
        }

        $bytes = $this->drain();

        if ($bytes === '') {
            return;
        }

        $this->flushing = true;

        try {
            $writer->write($bytes);
        } catch (\Throwable $error) {
            $this->bytes = $bytes . \substr($this->bytes, $this->offset);
            $this->offset = 0;

            throw $error;
        } finally {
            $this->flushing = false;
        }
    }

    // ------------------------------------------------------------ private

    /**
     * @param non-negative-int $length
     */
    private function eof(int $length): UnexpectedEof
    {
        return new UnexpectedEof(\sprintf(
            'Expected %d bytes, but only %d available.',
            $length,
            \strlen($this->bytes) - $this->offset,
        ));
    }

    private function compact(): void
    {
        if ($this->offset === \strlen($this->bytes)) {
            $this->bytes = '';
            $this->offset = 0;
        } elseif (
            // the threshold only decides when the memory of the bytes read is freed
            // @infection-ignore GreaterThanOrEqualTo, GreaterThanOrEqualToNegotiation
            $this->offset >= self::COMPACT_THRESHOLD
        ) {
            $this->bytes = \substr($this->bytes, $this->offset);
            $this->offset = 0;
        }
    }
}
