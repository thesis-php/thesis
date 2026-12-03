<?php

declare(strict_types=1);

use Thesis\Async\Group;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Time\sec;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

async(static function (Group $group): void {
    $group->task(static function (): void {
        for ($i = 1; $i <= 10; ++$i) {
            echo "coroutine #1: {$i}\n";
            delay(sec(1));
        }
    });

    $group->task(static function (): void {
        for ($i = 1; $i <= 20; ++$i) {
            echo "coroutine #2: {$i}\n";
            delay(sec(0.5));
        }
    });
});
