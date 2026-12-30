<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

final readonly class SessionExpirationTest
{
    /**
     * @param non-negative-int $startedAtMs
     * @param non-negative-int $roundTripMs
     * @param positive-int $lifetimeMs
     */
    #[Test]
    #[DataSet([10_000, 100, 5000, 14_000, 14_000])]
    #[DataSet([10_000, 2000, 5000, 12_800, 12_800])]
    #[DataSet([10_000, 100, 60_000, 67_000, 68_800])]
    #[DataSet([10_000, 3000, 1000, 10_000, 10_000])]
    public function expiresBeforeBrokerEndsSession(
        int $startedAtMs,
        int $roundTripMs,
        int $lifetimeMs,
        int $minExpectedMs,
        int $maxExpectedMs,
    ): void {
        $expiresAtNs = sessionExpiration(
            startedAtNs: $startedAtMs * 1_000_000,
            roundTripNs: $roundTripMs * 1_000_000,
            lifetimeMs: $lifetimeMs,
        );

        Assert::int($expiresAtNs)->between($minExpectedMs * 1_000_000, $maxExpectedMs * 1_000_000);
    }
}
