<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Hasher;

use Thesis\Kafka\Producer\Hasher;

/**
 * MurmurHash2, the exact variant used by the Apache Kafka Java client.
 * Compatibility with Java / librdkafka / franz-go matters: records with the same key must end up on the same partition
 * regardless of which client wrote them, otherwise per-key ordering guarantees break across the cluster.
 *
 * @see https://github.com/apache/kafka/blob/trunk/clients/src/main/java/org/apache/kafka/common/utils/Utils.java#L503
 * @api
 */
final class Murmur2 implements Hasher
{
    private const int SEED = 0x9747B28C;
    private const int M    = 0x5BD1E995;
    private const int R    = 24;
    private const int MASK = 0xFFFFFFFF;

    #[\Override]
    public function hash(string $key): int
    {
        $length = \strlen($key);

        /** @var list<int> */
        $bytes = unpack('C*', $key);

        $hash = (self::SEED ^ $length) & self::MASK;

        $blocks = $length >> 2;

        for ($i = 0; $i < $blocks; ++$i) {
            $i4 = $i * 4 + 1;
            $block = $bytes[$i4] // @phpstan-ignore offsetAccess.notFound (Full block.)
                | ($bytes[$i4 + 1] << 8) // @phpstan-ignore offsetAccess.notFound (Full block.)
                | ($bytes[$i4 + 2] << 16) // @phpstan-ignore offsetAccess.notFound (Full block.)
                | ($bytes[$i4 + 3] << 24); // @phpstan-ignore offsetAccess.notFound (Full block.)

            $block = ($block * self::M) & self::MASK;
            // Java's "k ^= k >>> r" — since $block is already masked to 32 bits,
            // PHP's >> behaves as unsigned shift on it.
            $block = ($block ^ ($block >> self::R)) & self::MASK;
            $block = ($block * self::M) & self::MASK;
            $hash = ($hash * self::M) & self::MASK;
            $hash ^= $block;
        }

        $tail = $length & 3;
        $tailOffset = ($length & ~3) + 1;

        if ($tail >= 3) {
            $hash ^= $bytes[$tailOffset + 2] << 16; // @phpstan-ignore offsetAccess.notFound (Tail length checked.)
        }

        if ($tail >= 2) {
            $hash ^= $bytes[$tailOffset + 1] << 8; // @phpstan-ignore offsetAccess.notFound (Tail length checked.)
        }

        if ($tail >= 1) {
            $hash ^= $bytes[$tailOffset]; // @phpstan-ignore offsetAccess.notFound (Tail length checked.)
            $hash = ($hash * self::M) & self::MASK;
        }

        $hash ^= ($hash & self::MASK) >> 13;
        $hash = ($hash * self::M) & self::MASK;
        $hash ^= ($hash & self::MASK) >> 15;

        return $hash > 0x7FFFFFFF ? $hash - 0x100000000 : $hash;
    }
}
