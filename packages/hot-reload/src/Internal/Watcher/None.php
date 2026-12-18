<?php

declare(strict_types=1);

namespace Thesis\HotReload\Internal\Watcher;

use Thesis\Async\Group;
use Thesis\HotReload\Internal\Watcher;

/**
 * @internal
 */
final class None implements Watcher
{
    public function run(Group $group): void {}

    public function refresh(): void {}
}
