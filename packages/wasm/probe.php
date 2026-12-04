<?php

declare(strict_types=1);
use Io\Poll\Context;
use function Thesis\Async\{all, delay};
use function Thesis\Time\ms;

echo 'PHP ', PHP_VERSION, ' (', PHP_INT_SIZE * 8, " bit)\n";
$fiber = new Fiber(static fn() => Fiber::suspend());
$fiber->start();
$fiber->resume();
echo "Fiber resumed\n";

$poll = new Context();
echo 'Poll backend: ', $poll->getBackend()->name, "\n";

$finished = [];
$start = hrtime(true);
$task = static function (int $milliseconds) use (&$finished, $start) {
    echo "Start timer: {$milliseconds} ms\n";
    delay(ms($milliseconds));
    $finished[] = $milliseconds;
    printf("Timer %d ms resumed at +%.0f ms\n", $milliseconds, (hrtime(true) - $start) / 1_000_000);
};

all([static fn() => $task(600), static fn() => $task(200)]);

if ($finished !== [200, 600]) {
    throw new RuntimeException('Unexpected timer order');
}
