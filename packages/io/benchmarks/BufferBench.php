<?php

declare(strict_types=1);

namespace Thesis\Io\Benchmarks;

use Tally\Attribute\Constant;
use Tally\Attribute\DataProvider;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;
use Thesis\Io\Buffer;

#[Warmup(1)]
final class BufferBench
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function batches(): iterable
    {
        foreach ([64, 256, 1024] as $count) {
            yield "messages-{$count}" => [$count];
        }
    }

    /**
     * Patching each length must not copy the entire batch.
     */
    #[DataProvider('batches')]
    #[Linear('count')]
    public function benchFrames(int $count): void
    {
        $buffer = new Buffer();

        for ($i = 0; $i < $count; ++$i) {
            $buffer->writeUint8(1)->writeUint16(5);
            $mark = $buffer->reserve(4);
            $buffer->writeUint16(60)->writeUint16(40)->writeUint8(4)->write('test');
            $buffer->patchUint32($mark, $buffer->sizeSince($mark) - 4);
        }

        for ($i = 0; $i < $count; ++$i) {
            $buffer->readUint8();
            $buffer->readUint16();
            $body = $buffer->slice($buffer->readUint32());
            $body->skip(4);

            if ($body->read($body->readUint8()) !== 'test') {
                throw new \LogicException('Wrong frame payload.');
            }
        }
    }

    #[DataProvider('batches')]
    #[Linear('count')]
    public function benchVarints(int $count): void
    {
        $buffer = new Buffer();

        for ($i = 0; $i < $count; ++$i) {
            $buffer->writeUvarint(8)->writeUvarint(150)->writeVarint(-20_000)->writeUvarint(-1);
        }

        for ($i = 0; $i < $count; ++$i) {
            $buffer->readUvarint();
            $buffer->readUvarint();
            $buffer->readVarint();

            if ($buffer->readUvarint() !== -1) {
                throw new \LogicException('Wrong 64-bit pattern.');
            }
        }
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function payloads(): iterable
    {
        foreach ([1024, 64 * 1024, 1024 * 1024] as $size) {
            yield "bytes-{$size}" => [$size, pack('N', $size) . str_repeat('x', $size)];
        }
    }

    /**
     * Reading a header and skipping the payload should cost the same for any payload size.
     */
    #[DataProvider('payloads')]
    #[Constant('size')]
    public function benchSkipPayload(int $size, string $bytes): void
    {
        $buffer = new Buffer(bytes: $bytes);

        if ($buffer->readUint32() !== $size) {
            throw new \LogicException('Wrong payload length.');
        }

        $buffer->skip($size);
    }
}
