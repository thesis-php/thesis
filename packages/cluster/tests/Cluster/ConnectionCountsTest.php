<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Cluster\Internal\ConnectionCounts;
use Thesis\Io\Stream;
use function Thesis\Async\checkpoint;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

#[Test]
final class ConnectionCountsTest
{
    public function oneWorkerGetsEveryConnection(): void
    {
        $counts = new ConnectionCounts(1);
        Assert::same($counts->assign(), 0);
        Assert::same($counts->assign(), 0);
    }

    public function rotatesAfterTheLastAssignmentAndReadsSplitAndCombinedReports(): void
    {
        timeout(sec(2), static function (Group $group) {
            $counts = new ConnectionCounts(3);

            for ($i = 0; $i < 12; ++$i) {
                Assert::same($counts->assign(), $i % 3);
            }

            [$parent, $worker] = self::pair();
            $reader = $group->task(static fn() => $counts->receive(1, $parent));
            $worker->write("\x00\x00\x00");
            checkpoint();
            Assert::false($reader->isDone);
            Assert::same($counts->assign(), 0);
            $worker->write("\x02" . pack('N', 1));
            $worker->close();
            $reader->await();

            // [5, 1, 4]. Once workers 1 and 2 tie, the turn after 1 belongs to 2.
            Assert::same($counts->assign(), 1);
            Assert::same($counts->assign(), 1);
            Assert::same($counts->assign(), 1);
            Assert::same($counts->assign(), 2);
            Assert::same($counts->assign(), 1);
            Assert::same($counts->assign(), 2);
            Assert::same($counts->assign(), 0);
            $parent->close();
        });
    }

    public function rejectsMoreClosesThanHandoffs(): void
    {
        $counts = new ConnectionCounts(2);
        Assert::same($counts->assign(), 0);
        [$parent, $worker] = self::pair();
        $worker->write(pack('N', 2));
        $worker->close();
        $error = thrown(static fn() => $counts->receive(0, $parent));
        Assert::instanceOf($error, ClusterException::class);
        $parent->close();
    }

    public function aWorkerCanReportAllItsConnectionsClosedAtOnce(): void
    {
        $counts = new ConnectionCounts(2);
        Assert::same($counts->assign(), 0);
        Assert::same($counts->assign(), 1);
        [$parent, $worker] = self::pair();
        $worker->write(pack('N', 1));
        $worker->close();
        $counts->receive(1, $parent);
        Assert::same($counts->assign(), 1);
        $parent->close();
    }

    /**
     * @return array{Stream, Stream}
     */
    private static function pair(): array
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: 0);
        \assert(isset($pair[0], $pair[1]));

        return [new Stream($pair[0]), new Stream($pair[1])];
    }
}
