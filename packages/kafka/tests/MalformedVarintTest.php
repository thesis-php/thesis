<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Exception\UnexpectedEof;
use Thesis\Kafka\Exception\UnexpectedValue;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\PeerFault;
use function Thesis\Async\allSettled;
use function Thesis\Time\sec;

/**
 * The peer answers ApiVersions correctly. The bad varint is the first field
 * of the FindCoordinator response: its tagged fields of the header. So the
 * error comes from the varint and not from a fallback decode of ApiVersions.
 * A client cannot start on such a peer, so the request goes through the
 * internal cluster of the kit.
 */
final readonly class MalformedVarintTest
{
    #[Test]
    public function responseCutInsideVarintFailsWithUnexpectedEof(): void
    {
        Kafka::connect()->timeout(sec(10))->test(static function (Kafka $kafka): void {
            $peer = $kafka->brokenPeer(PeerFault::CutVarint);
            $cluster = $kafka->cluster(seeds: [$peer->endpoint]);

            Assert::same(self::failure($cluster), [UnexpectedEof::class, 'Varint at offset 4 ends after 1 byte(s)']);
            Assert::same($peer->accepted, 1);
        });
    }

    #[Test]
    public function varintOfElevenBytesFailsWithUnexpectedValue(): void
    {
        Kafka::connect()->timeout(sec(10))->test(static function (Kafka $kafka): void {
            $peer = $kafka->brokenPeer(PeerFault::LongVarint);
            $cluster = $kafka->cluster(seeds: [$peer->endpoint]);

            Assert::same(
                self::failure($cluster),
                [UnexpectedValue::class, 'Varint at offset 4 does not fit in 64 bits'],
            );
            Assert::same($peer->accepted, 1);
        });
    }

    /**
     * @return ?array{class-string, string} class and message of the error
     */
    private static function failure(Cluster $cluster): ?array
    {
        $outcomes = allSettled([
            static fn() => $cluster->request(new Generated\FindCoordinatorRequest(
                key: 'thesis-group-malformed-varint',
                keyType: 0,
                coordinatorKeys: ['thesis-group-malformed-varint'],
            )),
        ]);

        $failure = $outcomes[0]->error;

        return $failure === null ? null : [$failure::class, $failure->getMessage()];
    }
}
