<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\Net\Socket;

#[Test]
final class ConnectionPoolTest
{
    public function reusesTheNewestSocketOfAnOriginAndEvictsTheOldestOverall(): void
    {
        [$a, $peerA] = Socket::pair();
        [$b, $peerB] = Socket::pair();
        [$c, $peerC] = Socket::pair();
        [$d, $peerD] = Socket::pair();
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
        [$first, $firstPeer] = Socket::pair();
        [$last, $lastPeer] = Socket::pair();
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
