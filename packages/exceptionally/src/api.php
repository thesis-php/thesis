<?php

declare(strict_types=1);

namespace Thesis;

use Thesis\Exceptionally\Internal\ErrorHandler;

/**
 * Calls $fn and propagates any exception it throws.
 * Selected levels are thrown even under suppression. Errors at other levels go to the previous handler.
 * The callable must stay in the current fiber and restore any error handlers it installs.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return (T is false ? never : T)
 * @throws \ErrorException if $fn triggers a selected error or returns false
 */
function exceptionally(callable $fn, int $levels = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED): mixed
{
    return ErrorHandler::run($fn, $levels, reportedOnly: false);
}

/**
 * Calls $fn and propagates any exception it throws.
 * Suppressed errors and errors at other levels go to the previous handler.
 * The callable must stay in the current fiber and restore any error handlers it installs.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return (T is false ? never : T)
 * @throws \ErrorException if $fn triggers a reported error at a selected level or returns false
 */
function exceptionallyIfReported(callable $fn, int $levels = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED): mixed
{
    return ErrorHandler::run($fn, $levels, reportedOnly: true);
}
