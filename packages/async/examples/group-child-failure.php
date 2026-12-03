<?php

declare(strict_types=1);

use Thesis\Async\Group;
use function Thesis\Async\async;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

try {
    async(static function (Group $group) {
        $group->task(static function () {
            throw new RuntimeException('Receipt printer is offline.');
        });
    });

    echo "Checkout complete.\n";
} catch (RuntimeException $error) {
    echo "Checkout failed: {$error->getMessage()}\n";
}
