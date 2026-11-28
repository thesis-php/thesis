<?php

declare(strict_types=1);

use function Thesis\AsyncX\task;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

try {
    task(static function () {
        task(static function () {
            throw new RuntimeException('Receipt printer is offline.');
        })->await();
    })->await();

    echo "Checkout complete.\n";
} catch (RuntimeException $error) {
    echo "Checkout failed: {$error->getMessage()}\n";
}
