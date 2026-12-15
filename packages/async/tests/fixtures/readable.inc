<?php

declare(strict_types=1);

/** @var \Thesis\Async\StreamWatcher $watcher */
gc_collect_cycles();

return $watcher->awaitReadable();
