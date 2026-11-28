<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
\define(
    __NAMESPACE__ . '\LOOP',
    new \ReflectionClass(Loop::class)->newLazyProxy(Loop::get(...)),
);

/**
 * @internal
 * @var \WeakMap<object, TaskNode>
 */
const CURRENT_TASK = new \WeakMap();
