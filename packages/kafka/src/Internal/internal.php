<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Async\Mutex;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Consumer\GroupMember;
use Thesis\Kafka\Exception;
use Thesis\Kafka\NetworkException;
use Thesis\Kafka\Protocol\Generated\ApiKey;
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
 * Unlike Mutex::synchronized(), a nested call must acquire its own permit.
 *
 * @internal
 * @template T
 * @param callable(): T $fn
 * @param-immediately-invoked-callable $fn
 * @return T
 * @throws \Throwable
 */
function locked(Mutex $mutex, callable $fn): mixed
{
    $lock = $mutex->acquire();

    try {
        return $fn();
    } finally {
        $lock->release();
    }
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

/**
 * KIP-219. Earlier versions delayed the response itself. APIs added later throttle from v0.
 *
 * @internal
 */
function shouldThrottle(ApiKey $key, int $version): bool
{
    /** @var array<int, positive-int> $firstVersion */
    static $firstVersion = [
        ApiKey::Produce->value => 6,
        ApiKey::Fetch->value => 8,
        ApiKey::ListOffsets->value => 3,
        ApiKey::Metadata->value => 6,
        ApiKey::OffsetCommit->value => 4,
        ApiKey::OffsetFetch->value => 4,
        ApiKey::FindCoordinator->value => 2,
        ApiKey::JoinGroup->value => 3,
        ApiKey::Heartbeat->value => 2,
        ApiKey::LeaveGroup->value => 2,
        ApiKey::SyncGroup->value => 2,
        ApiKey::DescribeGroups->value => 2,
        ApiKey::ListGroups->value => 2,
        ApiKey::ApiVersions->value => 2,
        ApiKey::CreateTopics->value => 3,
        ApiKey::DeleteTopics->value => 2,
        ApiKey::DeleteRecords->value => 1,
        ApiKey::InitProducerId->value => 1,
        ApiKey::AddPartitionsToTxn->value => 1,
        ApiKey::AddOffsetsToTxn->value => 1,
        ApiKey::EndTxn->value => 1,
        ApiKey::TxnOffsetCommit->value => 1,
        ApiKey::DescribeAcls->value => 1,
        ApiKey::CreateAcls->value => 1,
        ApiKey::DeleteAcls->value => 1,
        ApiKey::DescribeConfigs->value => 2,
        ApiKey::AlterConfigs->value => 1,
        ApiKey::AlterReplicaLogDirs->value => 1,
        ApiKey::DescribeLogDirs->value => 1,
        ApiKey::CreatePartitions->value => 1,
        ApiKey::CreateDelegationToken->value => 1,
        ApiKey::RenewDelegationToken->value => 1,
        ApiKey::ExpireDelegationToken->value => 1,
        ApiKey::DescribeDelegationToken->value => 1,
        ApiKey::DeleteGroups->value => 1,
    ];

    return $version >= ($firstVersion[$key->value] ?? 0);
}
