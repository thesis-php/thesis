<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Testo\Assert;
use Testo\Test;
use function Thesis\Net\socketPair;

#[Test]
final class ConnectionPoolTest
{
    public function reusesTheNewestSocketOfAnOriginAndEvictsTheOldestOverall(): void
    {
        [$a, $peerA] = socketPair();
        [$b, $peerB] = socketPair();
        [$c, $peerC] = socketPair();
        [$d, $peerD] = socketPair();
        $pool = new ConnectionPool(3);
        $pool->release('one', $a);
        $pool->release('two', $b);
        $pool->release('one', $c);
        Assert::same($pool->take('one'), $c);
        $pool->release('one', $c);
        $pool->release('three', $d);
        Assert::true($a->isClosed);
        Assert::same($pool->take('two'), $b);
        Assert::null($pool->take('two'));
        unset($pool);
        Assert::false($b->isClosed);
        Assert::true($c->isClosed);
        Assert::true($d->isClosed);
        $b->close();

        foreach ([$peerA, $peerB, $peerC, $peerD] as $peer) {
            $peer->close();
        }
    }

    public function discardsASocketWithUnsolicitedBytesAndTriesTheNextOne(): void
    {
        [$first, $firstPeer] = socketPair();
        [$last, $lastPeer] = socketPair();
        $pool = new ConnectionPool(2);
        $pool->release('origin', $first);
        $pool->release('origin', $last);
        $lastPeer->write('x');
        Assert::same($pool->take('origin'), $first);
        Assert::true($last->isClosed);
        new ConnectionPool(0)->release('origin', $first);
        Assert::true($first->isClosed);
        $firstPeer->close();
        $lastPeer->close();
    }
}
