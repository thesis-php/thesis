<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Consumer\GroupMember;
use Thesis\Kafka\Exception;
use Thesis\Kafka\NetworkException;
use Time\Duration;
use function Thesis\Async\now;
use function Thesis\Time\ms;
use function Thesis\Time\toNs;

/**
 * The time of the event loop in nanoseconds: monotonic, and virtual in a test on virtual time.
 *
 * @internal
 */
function nowNs(): int
{
    return toNs(now());
}

/**
 * The delay before the next attempt: 100 ms doubled per attempt, at most 1 s, then 50–100% of that.
 *
 * @internal
 * @param positive-int $attempt the number of the attempt that failed, from 1
 */
function backoff(int $attempt): Duration
{
    $half = min(50 << min($attempt - 1, 10), 500);

    return ms($half + random_int(0, $half));
}

/**
 * @internal
 */
function isNetwork(Exception $exception): bool
{
    return $exception instanceof NetworkException;
}

/**
 * Cancels a daemon and waits until it has finished its cleanup.
 *
 * @internal
 * @param ?Task<mixed> $daemon
 */
function stopDaemon(?Task $daemon): void
{
    if ($daemon === null) {
        return;
    }

    $daemon->cancel();

    try {
        $daemon->await();
    } catch (TaskCancelled) {
    }
}

/**
 * When to authenticate again, as nanoseconds of {@see nowNs()}: before the broker ends the SASL session (KIP-368).
 * The network and the broker have already used a part of the lifetime, and a random share of it spreads
 * the clients, so that they do not authenticate all at once. As franz-go does (`broker.doSasl`).
 *
 * @internal
 * @param int $startedAtNs when the last SaslAuthenticate request was sent
 * @param non-negative-int $roundTripNs how long its answer took
 * @param positive-int $lifetimeMs the session lifetime that the broker returned
 */
function sessionExpiration(int $startedAtNs, int $roundTripNs, int $lifetimeMs): int
{
    $lifetimeNs = $lifetimeMs * 1_000_000;
    $minPessimismNs = max(1_000_000_000, (int) ($roundTripNs * 1.1));
    $maxPessimismNs = (int) ($lifetimeNs * (0.05 - 0.03 * random_int(0, 1000) / 1000));

    return $startedAtNs + max($lifetimeNs - max($minPessimismNs, $maxPessimismNs), 0);
}

/**
 * A static member keeps its place across restarts even when its member id changes.
 *
 * @internal
 */
function compareMembers(GroupMember $a, GroupMember $b): int
{
    if ($a->groupInstanceId === null && $b->groupInstanceId === null) {
        return strcmp($a->memberId, $b->memberId);
    }

    if ($a->groupInstanceId === null) {
        return 1;
    }

    if ($b->groupInstanceId === null) {
        return -1;
    }

    return strcmp($a->groupInstanceId, $b->groupInstanceId);
}
