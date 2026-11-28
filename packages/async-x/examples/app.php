<?php

declare(strict_types=1);

use Thesis\AsyncX\Group;
use function Thesis\AsyncX\task;
use function Thesis\AsyncX\delay;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

task(static function (Group $group): void {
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
})->await();

ZERO
