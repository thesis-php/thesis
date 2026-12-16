<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\TestoPlugin\VirtualTime;
use Time\Duration;
use Time\TimeException;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\queue;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class DnsResolverTest
{
    public function cancellingTheLookupTaskLeavesTheCallerActive(): void
    {
        async(static function (Group $group) {
            $resolver = new DnsResolver([new InetAddress('127.0.0.1', 53)]);
            queue($group->cancelChildren(...));
            Assert::instanceOf(thrown(static fn() => $resolver->resolve('db.test')), TaskCancelled::class);

            queue($group->cancelChildren(...));
            $error = thrown(static fn() => Socket::connect('db.test', 80, resolver: $resolver));
            Assert::instanceOf($error, TaskCancelled::class);
        });
    }

    public function lookupAndConnectPropagateDeadlineOverflow(): void
    {
        $resolver = new DnsResolver(
            nameservers: [new InetAddress('127.0.0.1', 53)],
            timeout: Duration::fromSeconds(9_223_372_035, 999_999_999),
        );
        Assert::instanceOf(thrown(static fn() => $resolver->resolve('db.test')), TimeException::class);
        $error = thrown(static fn() => Socket::connect('db.test', 80, resolver: $resolver));
        Assert::instanceOf($error, TimeException::class);
    }

    public function resolvesBothFamiliesIpv6First(): void
    {
        $zone = new Zone(a: ['10.0.0.1', '10.0.0.2'], aaaa: ['fd00::1']);

        [$addresses, $queries] = self::resolve(['db.test' => $zone], 'DB.test');

        Assert::same($addresses, ['fd00::1', '10.0.0.1', '10.0.0.2']);
        Assert::same($queries, ['udp db.test AAAA', 'udp db.test A']);
    }

    public function concurrentLookupsFillTheCacheOnce(): void
    {
        timeout(sec(2), static function (Group $group) {
            $dns = FakeDns::start($group, ['db.test' => new Zone(a: ['10.0.0.1'], aaaa: ['fd00::1'])]);
            $resolver = new DnsResolver([$dns->address]);
            $first = $group->task(static fn() => $resolver->resolve('DB.TEST'));
            $second = $group->task(static fn() => $resolver->resolve('db.test'));

            Assert::same($resolver->resolve('db.test'), ['fd00::1', '10.0.0.1']);
            // The first waiter holds the next turn at the lock. A cache hit can still return immediately.
            Assert::same($resolver->resolve('db.test'), ['fd00::1', '10.0.0.1']);
            Assert::false($first->isDone);
            Assert::same($first->await(), ['fd00::1', '10.0.0.1']);
            Assert::same($second->await(), ['fd00::1', '10.0.0.1']);

            Assert::same($dns->queries, ['udp db.test AAAA', 'udp db.test A']);
        });
    }

    public function aWaiterRetriesAfterTheFirstLookupIsCancelled(): void
    {
        timeout(sec(2), static function (Group $group) {
            $dns = FakeDns::start($group, [
                'db.test' => new Zone(aaaa: ['fd00::1'], silentA: true),
                'other.test' => self::a('10.0.0.2'),
            ]);
            $resolver = new DnsResolver([$dns->address], timeout: ms(250), attempts: 1);
            $first = $group->task(static fn() => $resolver->resolve('db.test'));

            while (!\in_array('udp db.test A', $dns->queries, strict: true)) {
                checkpoint();
            }

            $leaving = $group->task(static fn() => $resolver->resolve('db.test'));
            $waiting = $group->task(static fn() => $resolver->resolve('db.test'));
            Assert::same($resolver->resolve('other.test'), ['10.0.0.2']);
            $leaving->cancel();
            Assert::instanceOf(thrown($leaving->await(...)), TaskCancelled::class);
            Assert::false($first->isDone);
            $first->cancel();
            Assert::instanceOf(thrown($first->await(...)), TaskCancelled::class);

            Assert::same($waiting->await(), ['fd00::1']);
            Assert::same(array_count_values($dns->queries)['udp db.test A'] ?? 0, 2);
        });
    }

    public function takesTheAddressesBehindACname(): void
    {
        $zone = new Zone(a: ['10.0.0.1'], cname: 'web.test');

        [$addresses] = self::resolve(['www.test' => $zone], 'www.test');

        Assert::same($addresses, ['10.0.0.1']);
    }

    #[VirtualTime]
    public function expiresAnAliasWhenItsCnameExpires(): void
    {
        async(static function (Group $group) {
            $zone = new Zone(a: ['10.0.0.1'], ttl: 300, cname: 'blue.test', cnameTtl: 5);
            $dns = FakeDns::start($group, ['db.test' => $zone]);
            $resolver = new DnsResolver([$dns->address]);
            $resolver->resolve('db.test');
            $dns->queries = [];
            delay(sec(4));
            $resolver->resolve('db.test');
            Assert::same($dns->queries, []);
            delay(sec(1));
            $resolver->resolve('db.test');
            Assert::same($dns->queries, ['udp db.test AAAA', 'udp db.test A']);
        });
    }

    public function asksForAnInternationalizedNameInItsAsciiForm(): void
    {
        [$addresses, $queries] = self::resolve(['xn--e1afmkfd.test' => self::a('10.0.0.1')], 'Пример.test');

        Assert::same($addresses, ['10.0.0.1']);
        Assert::same($queries, ['udp xn--e1afmkfd.test AAAA', 'udp xn--e1afmkfd.test A']);
    }

    public function rejectsAnInternationalizedNameWithATooLongLabel(): void
    {
        $host = str_repeat('я', 70) . '.test';
        Expect::exception(DnsFailed::class)->withMessage("\"{$host}\" is not a valid host name.");

        new DnsResolver([new InetAddress(ip: '127.0.0.1', port: 1)])->resolve($host);
    }

    public function failsForAMissingHost(): void
    {
        Expect::exception(DnsFailed::class)->withMessage('Host "missing.test" not found.');

        self::resolve([], 'missing.test');
    }

    public function failsForAHostWithoutAddresses(): void
    {
        Expect::exception(DnsFailed::class)->withMessage('Host "empty.test" not found.');

        self::resolve(['empty.test' => new Zone()], 'empty.test');
    }

    public function triesTheSearchDomainsFirstForAShortName(): void
    {
        [$addresses, $queries] = self::resolve(
            zone: ['db' => self::a('10.0.0.9'), 'db.cluster.test' => self::a('10.0.0.1')],
            host: 'db',
            search: ['svc.test', 'cluster.test'],
        );

        Assert::same($addresses, ['10.0.0.1']);
        Assert::same($queries, [
            'udp db.svc.test AAAA',
            'udp db.svc.test A',
            'udp db.cluster.test AAAA',
            'udp db.cluster.test A',
        ]);
    }

    public function triesTheNameAsIsFirstWithEnoughDots(): void
    {
        [$addresses, $queries] = self::resolve(
            zone: ['db.test.cluster.test' => self::a('10.0.0.1')],
            host: 'db.test',
            search: ['svc.test', 'cluster.test'],
        );

        Assert::same($addresses, ['10.0.0.1']);
        Assert::same($queries, [
            'udp db.test AAAA',
            'udp db.test A',
            'udp db.test.svc.test AAAA',
            'udp db.test.svc.test A',
            'udp db.test.cluster.test AAAA',
            'udp db.test.cluster.test A',
        ]);
    }

    public function skipsTheSearchDomainsForAnAbsoluteName(): void
    {
        [, $queries] = self::resolve(['db' => self::a('10.0.0.1')], 'db.', search: ['svc.test']);

        Assert::same($queries, ['udp db AAAA', 'udp db A']);
    }

    public function cachesAnAbsoluteNameApartFromTheSameNameWithSearchDomains(): void
    {
        $zone = ['db' => self::a('10.0.0.9'), 'db.cluster.test' => self::a('10.0.0.1')];

        $addresses = async(static function (Group $group) use ($zone) {
            $dns = FakeDns::start($group, $zone);
            $resolver = new DnsResolver(nameservers: [$dns->address], search: ['cluster.test']);

            return [$resolver->resolve('db'), $resolver->resolve('db.'), $resolver->resolve('db')];
        });

        Assert::same($addresses, [['10.0.0.1'], ['10.0.0.9'], ['10.0.0.1']]);
    }

    public function retriesOverTcpIfTruncated(): void
    {
        $zone = new Zone(a: ['10.0.0.1'], truncated: true);

        [$addresses, $queries] = self::resolve(['big.test' => $zone], 'big.test');

        Assert::same($addresses, ['10.0.0.1']);
        Assert::same(\array_slice($queries, 0, 2), ['udp big.test AAAA', 'udp big.test A']);
        // Both families connect over TCP at once, and the kernel decides whose connection is ready first.
        $tcp = \array_slice($queries, 2);
        sort($tcp);
        Assert::same($tcp, ['tcp big.test A', 'tcp big.test AAAA']);
    }

    public function readsATcpAnswerThatComesInPieces(): void
    {
        $zone = new Zone(a: ['10.0.0.1'], truncated: true, byteByByte: true);

        [$addresses] = self::resolve(['big.test' => $zone], 'big.test');

        Assert::same($addresses, ['10.0.0.1']);
    }

    public function rejectsATcpAnswerToAnotherQuery(): void
    {
        Expect::exception(DnsFailed::class)->withMessageContaining('The answer is to another query.');

        self::resolve(['big.test' => new Zone(a: ['10.0.0.1'], truncated: true, anotherId: true)], 'big.test');
    }

    public function asksTheNextServerIfOneFailsOrIsSilent(): void
    {
        // bounded: a silent server is given the timeout of the resolver, not the default one
        $addresses = timeout(sec(1), static fn() => async(static function (Group $group) {
            $failing = FakeDns::start($group, ['db.test' => new Zone(rcode: 2)]);
            $silent = FakeDns::start($group, ['db.test' => new Zone(silent: true)]);
            $working = FakeDns::start($group, ['db.test' => self::a('10.0.0.1')]);
            $resolver = new DnsResolver(
                nameservers: [$failing->address, $silent->address, $working->address],
                timeout: ms(50),
            );

            return $resolver->resolve('db.test');
        }));

        Assert::same($addresses, ['10.0.0.1']);
    }

    public function asksTheNextServerIfOneRefuses(): void
    {
        $addresses = async(static function (Group $group) {
            $working = FakeDns::start($group, ['db.test' => self::a('10.0.0.1')]);
            $resolver = new DnsResolver(nameservers: [self::closedPort(), $working->address], attempts: 1);

            return $resolver->resolve('db.test');
        });

        Assert::same($addresses, ['10.0.0.1']);
    }

    #[DataSet(['udp', new Zone(silent: true)])]
    #[DataSet(['tcp', new Zone(a: ['10.0.0.1'], truncated: true, byteByByte: true)])]
    public function closesTheSocketsOfACancelledQuery(string $transport, Zone $zone): void
    {
        $before = get_resources('stream');
        $opened = timeout(sec(2), static function (Group $group) use ($transport, $zone, $before) {
            $dns = FakeDns::start($group, ['db.test' => $zone]);
            $resolving = $group->task(static fn() => new DnsResolver([$dns->address])->resolve('db.test'));

            while (!\in_array("{$transport} db.test A", $dns->queries, strict: true)) {
                checkpoint();
            }

            // Keep the descriptors alive so PHP's reference counting cannot close them for the resolver.
            $opened = array_diff_key(get_resources('stream'), $before);
            $resolving->cancel();
            Assert::instanceOf(thrown($resolving->await(...)), TaskCancelled::class);

            return $opened;
        });

        Assert::notSame($opened, []);

        foreach ($opened as $stream) {
            Assert::false(\is_resource($stream));
        }
    }

    #[DataSet([1, 'format error'])]
    #[DataSet([2, 'server failure'])]
    #[DataSet([4, 'not implemented'])]
    #[DataSet([5, 'refused'])]
    #[DataSet([9, 'response code 9'])]
    public function reportsWhatTheServersSaidOnceForEveryAttempt(int $rcode, string $said): void
    {
        [$message, $queries] = async(static function (Group $group) use ($rcode) {
            $failing = FakeDns::start($group, ['db.test' => new Zone(rcode: $rcode)]);

            try {
                new DnsResolver([$failing->address], attempts: 2)->resolve('db.test');
                $message = null;
            } catch (DnsFailed $exception) {
                // the port is random
                $message = str_replace((string) $failing->address->port, '%d', $exception->getMessage());
            }

            return [$message, $failing->queries];
        });

        Assert::same($message, "Failed to resolve \"db.test\": db.test: 127.0.0.1:%d: {$said}");
        Assert::same(\count($queries), 4);
    }

    #[VirtualTime]
    #[DataSet([new Zone(aaaa: ['fd00::1'], silentA: true), 'fd00::1'])]
    #[DataSet([new Zone(a: ['10.0.0.1'], silentAaaa: true), '10.0.0.1'])]
    public function retriesWhenOneAddressFamilyTimesOut(Zone $zone, string $address): void
    {
        async(static function (Group $group) use ($zone, $address) {
            $dns = FakeDns::start($group, ['db.test' => $zone]);
            $resolver = new DnsResolver([$dns->address], timeout: ms(50), attempts: 1);
            Assert::same($resolver->resolve('db.test'), [$address]);
            $dns->queries = [];

            Assert::same($resolver->resolve('db.test'), [$address]);
            Assert::same($dns->queries, ['udp db.test AAAA', 'udp db.test A']);
        });
    }

    #[VirtualTime]
    public function anAnswerCanExpireWhileWaitingForTheOtherFamily(): void
    {
        timeout(sec(10), static fn() => async(static function (Group $group) {
            $zone = new Zone(aaaa: ['fd00::1'], ttl: 1, silentA: true);
            $dns = FakeDns::start($group, ['db.test' => $zone]);
            $resolver = new DnsResolver([$dns->address], timeout: sec(2), attempts: 1);
            Assert::same($resolver->resolve('db.test'), ['fd00::1']);
            $dns->queries = [];

            Assert::same($resolver->resolve('db.test'), ['fd00::1']);
            Assert::contains($dns->queries, 'udp db.test AAAA');
        }));
    }

    #[VirtualTime]
    #[DataSet([2, 2])]
    #[DataSet([100_000, 86_400])]
    public function cachesForTheTtlUpToOneDay(int $ttl, int $expiresAfter): void
    {
        $zone = new Zone(a: ['10.0.0.1'], ttl: $ttl);

        $queries = async(static function (Group $group) use ($zone, $expiresAfter) {
            $dns = FakeDns::start($group, ['db.test' => $zone]);
            $resolver = new DnsResolver([$dns->address]);

            $resolver->resolve('db.test');
            delay(sec($expiresAfter - 1));
            $resolver->resolve('db.test');
            Assert::same(\count($dns->queries), 2);
            delay(sec(1));
            $resolver->resolve('db.test');

            return \count($dns->queries);
        });

        Assert::same($queries, 4);
    }

    #[VirtualTime]
    public function onlyACacheableAnswerEvictsTheOldestOfAFullCache(): void
    {
        async(static function (Group $group) {
            $zone = ['uncached.test' => new Zone(a: ['10.0.0.1'], ttl: 0), 'new.test' => self::a('10.0.0.1')];

            for ($i = 1; $i <= 1024; ++$i) {
                $zone["host{$i}.test"] = self::a('10.0.0.1');
            }

            $dns = FakeDns::start($group, $zone);
            $resolver = new DnsResolver([$dns->address]);

            for ($i = 1; $i <= 1024; ++$i) {
                $resolver->resolve("host{$i}.test");
            }

            $dns->queries = [];
            $resolver->resolve('uncached.test');
            $resolver->resolve('uncached.test');
            $resolver->resolve('host1.test');
            Assert::same($dns->queries, ['udp uncached.test AAAA', 'udp uncached.test A', 'udp uncached.test AAAA', 'udp uncached.test A']);

            $dns->queries = [];
            $resolver->resolve('new.test');
            $resolver->resolve('host2.test');
            $resolver->resolve('host1.test');

            Assert::same($dns->queries, ['udp new.test AAAA', 'udp new.test A', 'udp host1.test AAAA', 'udp host1.test A']);
        });
    }

    public function doesNotCacheAZeroTtl(): void
    {
        $zone = new Zone(a: ['10.0.0.1'], ttl: 0);

        $queries = async(static function (Group $group) use ($zone) {
            $dns = FakeDns::start($group, ['db.test' => $zone]);
            $resolver = new DnsResolver([$dns->address]);
            $resolver->resolve('db.test');
            $resolver->resolve('db.test');

            return \count($dns->queries);
        });

        Assert::same($queries, 4);
    }

    public function answersFromHostsWithoutAsking(): void
    {
        [$addresses, $queries] = self::resolve([], 'Db.Local', hosts: ['db.local' => ['10.0.0.5']]);

        Assert::same($addresses, ['10.0.0.5']);
        Assert::same($queries, []);
    }

    public function answersLocalhostAndIpAddressesWithoutAsking(): void
    {
        $nowhere = new InetAddress(ip: '127.0.0.1', port: 1);
        $resolver = new DnsResolver([$nowhere]);

        Assert::same($resolver->resolve('localhost'), ['::1', '127.0.0.1']);
        Assert::same($resolver->resolve('app.localhost'), ['::1', '127.0.0.1']);
        Assert::same($resolver->resolve('10.1.2.3'), ['10.1.2.3']);
    }

    public function readsTheSystemConfiguration(): void
    {
        Assert::notSame(DnsResolver::system()->resolve('localhost'), []);
        Assert::same(DnsResolver::system(), DnsResolver::system());
    }

    /**
     * This helper returns a UDP port with no current listener. The port refuses queries.
     */
    private static function closedPort(): InetAddress
    {
        $socket = stream_socket_server('udp://127.0.0.1:0', flags: STREAM_SERVER_BIND);
        \assert($socket !== false);
        $address = stream_socket_get_name($socket, remote: false);
        fclose($socket);
        \assert(\is_string($address));
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        \assert($port > 0 && $port <= 65535);

        return new InetAddress(ip: '127.0.0.1', port: $port);
    }

    /**
     * @param non-empty-string $ip
     */
    private static function a(string $ip): Zone
    {
        return new Zone(a: [$ip]);
    }

    /**
     * @param array<string, Zone> $zone
     * @param non-empty-string $host
     * @param list<non-empty-string> $search
     * @param array<non-empty-string, non-empty-list<non-empty-string>> $hosts
     * @return array{list<string>, list<string>} the addresses and the queries the server got
     */
    private static function resolve(array $zone, string $host, array $search = [], array $hosts = []): array
    {
        return async(static function (Group $group) use ($zone, $host, $search, $hosts) {
            $dns = FakeDns::start($group, $zone);
            $resolver = new DnsResolver(
                nameservers: [$dns->address],
                hosts: $hosts,
                search: $search,
                timeout: sec(1),
                attempts: 1,
            );

            return [$resolver->resolve($host), $dns->queries];
        });
    }
}
