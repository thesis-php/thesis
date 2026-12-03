<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Async\Cancelled;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\Server\Internal\BodyInput;
use Thesis\Io\Buffer;
use function Thesis\Async\async;
use function Thesis\Async\shield;
use function Thesis\Http\thrown;
use function Thesis\Net\socketPair;
use function Thesis\Time\sec;

#[Test]
#[Covers(BodyInput::class)]
final class BodyInputTest
{
    public function cancelledProbeLeavesReadyBytesForAShieldedRead(): void
    {
        [$socket, $peer] = socketPair();
        $input = new BodyInput(new Buffer(), $socket, sec(1), 1);
        $peer->write('x');
        $peer->closeWrite();

        try {
            async(static function (Group $group) use ($input) {
                $task = $group->task(static function () use ($group, $input) {
                    $group->cancelChildren();
                    Assert::instanceOf(thrown(static fn() => $input->read(1)), Cancelled::class);

                    shield(static function () use ($input) {
                        Assert::same($input->read(1), 'x');
                        Assert::null($input->read(1));
                    });
                });

                Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
            });
        } finally {
            $socket->close();
            $peer->close();
        }
    }
}
