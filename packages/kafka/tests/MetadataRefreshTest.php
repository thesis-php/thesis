<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Psr\Log\LogLevel;
use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Exception\AllBrokersFailed;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\MemoryLog;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

/**
 * The tests run on the proxied broker, so every connection of the client goes through the proxy,
 * and the client loses the broker when the proxy disconnects.
 */
final readonly class MetadataRefreshTest
{
    #[Test]
    public function failedPeriodicRefreshIsLoggedAndTriedAgain(): void
    {
        $log = new MemoryLog();

        Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            self::loseBrokerOfClientWithInterval($kafka, sec(1), $kafka->groupId());

            $failures = $kafka
                ->poll(static fn() => self::periodicFailures($log))
                ->expecting('two failed periodic refreshes in the log')
                ->describedBy(static fn(array $records) => \sprintf('%d failed refreshes', \count($records)))
                ->until(static fn(array $records) => \count($records) >= 2)
            ;

            foreach ($failures as $failure) {
                Assert::instanceOf($failure->context['exception'] ?? null, AllBrokersFailed::class);
            }
        });
    }

    #[Test]
    public function periodicRefreshRunsAtIntervalBelowOneSecond(): void
    {
        $log = new MemoryLog();

        Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            self::loseBrokerOfClientWithInterval($kafka, ms(200), $kafka->groupId());

            $kafka
                ->poll(static fn() => self::periodicFailures($log))
                ->expecting('a failed periodic refresh in the log')
                ->until(static fn(array $records) => $records !== [])
            ;

            $before = \count(self::periodicFailures($log));
            delay(ms(1500));
            $failures = \count(self::periodicFailures($log)) - $before;

            // The interval is 0.2 s, so about 7 refreshes fail in 1.5 s.
            // A slow failed refresh makes the period longer, so 3 is still possible.
            // A tight loop makes hundreds of records. Once per second makes 1 or 2.
            Assert::true($failures >= 3 && $failures <= 15, \sprintf('%d failed refreshes in 1.5 s', $failures));
        });
    }

    #[Test]
    public function failedPeriodicRefreshIsLoggedOnce(): void
    {
        $log = new MemoryLog();

        Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            self::loseBrokerOfClientWithInterval($kafka, ms(200), $kafka->groupId());

            $failures = $kafka
                ->poll(static fn() => self::periodicFailures($log))
                ->expecting('two failed periodic refreshes in the log')
                ->describedBy(static fn(array $records) => \sprintf('%d failed refreshes', \count($records)))
                ->until(static fn(array $records) => \count($records) >= 2)
            ;

            foreach ($failures as $failure) {
                Assert::instanceOf($failure->context['exception'] ?? null, AllBrokersFailed::class);
            }

            Assert::same(\count($log->records('metadata refresh failed')), 0);
        });
    }

    /**
     * @param non-empty-string $groupId
     */
    private static function loseBrokerOfClientWithInterval(Kafka $kafka, Duration $interval, string $groupId): void
    {
        [$proxy, $client] = $kafka->proxiedClient(metadataMaxAge: $interval);

        // The first request starts the periodic refresh.
        $response = $client->request(new Generated\FindCoordinatorRequest(
            key: $groupId,
            keyType: 0,
            coordinatorKeys: [$groupId],
        ));
        Assert::same(array_map(static fn($coordinator) => $coordinator->key, $response->coordinators), [$groupId]);

        $proxy->disconnect();
    }

    /**
     * @return list<LogRecord>
     */
    private static function periodicFailures(MemoryLog $log): array
    {
        return $log->records('periodic metadata refresh failed', LogLevel::WARNING);
    }
}
